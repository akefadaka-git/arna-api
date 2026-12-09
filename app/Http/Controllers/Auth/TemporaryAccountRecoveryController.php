<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User as CoreUser;
use MaaleArna\Arna\Core\Auth\Services\DeviceSessionService;
use MaaleArna\Arna\Core\Security\Services\SecurityEventService;

final class TemporaryAccountRecoveryController extends Controller
{
    private const USER_IDENTIFIER_COLUMNS = [
        'email' => 'email',
        'username' => 'username',
        'phone' => 'phone',
    ];

    public function show(Request $request): Response
    {
        $token = (string) $request->query('token', '');
        $email = strtolower(trim((string) $request->query('email', '')));
        abort_unless(
            strlen($token) >= 16 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false,
            404,
        );

        $target = CoreUser::query()->whereRaw('LOWER(email) = ?', [$email])
            ->where('is_active', true)->first();
        abort_unless($target instanceof CoreUser && Password::broker('users')->tokenExists($target, $token), 404);

        return response()->view('auth.temporary-account-recovery', [
            'email' => $email,
            'token' => $token,
        ])->withHeaders($this->privateHeaders());
    }

    public function recover(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'token' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'min:12', 'confirmed'],
            'new_email' => ['sometimes', 'nullable', 'string', 'email', 'max:255'],
            'username' => ['sometimes', 'nullable', 'string', 'min:3', 'max:100'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'shareholder_number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'employee_number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'wallet_account_number' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        $email = strtolower(trim($validated['email']));
        $target = CoreUser::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->where('is_active', true)
            ->first();

        if (! $target instanceof CoreUser) {
            throw ValidationException::withMessages(['token' => [__('passwords.token')]]);
        }

        $userTable = $target->getTable();
        $userChanges = [];
        foreach (self::USER_IDENTIFIER_COLUMNS as $input => $column) {
            $inputKey = $input === 'email' ? 'new_email' : $input;
            if (! array_key_exists($inputKey, $validated) || blank($validated[$inputKey])) {
                continue;
            }
            if (! Schema::hasColumn($userTable, $column)) {
                throw ValidationException::withMessages([$inputKey => ['This identifier is not supported by the current account schema.']]);
            }
            $value = $input === 'email'
                ? strtolower(trim((string) $validated[$inputKey]))
                : trim((string) $validated[$inputKey]);
            $duplicate = DB::table($userTable)
                ->whereRaw('LOWER('.$column.') = ?', [strtolower($value)])
                ->where($target->getKeyName(), '<>', $target->getKey())
                ->exists();
            if ($duplicate) {
                throw ValidationException::withMessages([$inputKey => ['This login identifier is already assigned to another account.']]);
            }
            $userChanges[$column] = $value;
            if ($input === 'email' && Schema::hasColumn($userTable, 'email_verified_at')) {
                $userChanges['email_verified_at'] = null;
            }
            if ($input === 'phone') {
                if (Schema::hasColumn($userTable, 'phone_verified_at')) {
                    $userChanges['phone_verified_at'] = null;
                }
                if (Schema::hasColumn($userTable, 'phone_verified')) {
                    $userChanges['phone_verified'] = false;
                }
            }
        }

        $tenantId = (int) ($target->default_tenant_id ?? 0);
        $domainChanges = [];
        foreach (['shareholder_number' => 'shareholders', 'employee_number' => 'employees', 'wallet_account_number' => 'wallet_account_identifiers'] as $input => $domainTable) {
            if (! array_key_exists($input, $validated) || blank($validated[$input])) {
                continue;
            }

            if ($domainTable === 'wallet_account_identifiers') {
                $schemaReady = $tenantId > 0
                    && Schema::hasTable('wallet_account_identifiers')
                    && Schema::hasColumns('wallet_account_identifiers', ['id', 'tenant_id', 'wallet_id', 'account_number', 'is_active', 'deleted_at'])
                    && Schema::hasTable('wallets')
                    && Schema::hasColumns('wallets', ['id', 'tenant_id', 'shareholder_id', 'is_active'])
                    && Schema::hasTable('shareholders')
                    && Schema::hasColumns('shareholders', ['id', 'tenant_id', 'user_id', 'representative_user_id', 'is_active']);
                if (! $schemaReady) {
                    throw ValidationException::withMessages([$input => ['The account has no supported tenant-scoped wallet identifier record.']]);
                }
                $records = DB::table('wallet_account_identifiers as identifiers')
                    ->join('wallets', function ($join) use ($tenantId): void {
                        $join->on('wallets.id', '=', 'identifiers.wallet_id')->where('wallets.tenant_id', '=', $tenantId);
                    })
                    ->join('shareholders', function ($join) use ($tenantId): void {
                        $join->on('shareholders.id', '=', 'wallets.shareholder_id')->where('shareholders.tenant_id', '=', $tenantId);
                    })
                    ->where('identifiers.tenant_id', $tenantId)
                    ->where('identifiers.is_active', true)
                    ->whereNull('identifiers.deleted_at')
                    ->where('wallets.is_active', true)
                    ->where('shareholders.is_active', true)
                    ->where(function ($builder) use ($target): void {
                        $builder->where('shareholders.user_id', $target->getKey())
                            ->orWhere('shareholders.representative_user_id', $target->getKey());
                    })
                    ->limit(2)
                    ->get(['identifiers.id']);
                if ($records->count() !== 1) {
                    throw ValidationException::withMessages([$input => ['Exactly one active tenant-scoped wallet identifier is required before changing this value.']]);
                }
                $value = strtoupper(trim((string) $validated[$input]));
                $duplicate = DB::table('wallet_account_identifiers')
                    ->where('tenant_id', $tenantId)
                    ->where('account_number', $value)
                    ->where('id', '<>', $records->first()->id)
                    ->exists();
                $column = 'account_number';
            } else {
                $requiredColumns = $domainTable === 'shareholders'
                    ? ['id', 'tenant_id', 'user_id', 'representative_user_id', 'shareholder_number', 'is_active']
                    : ['id', 'tenant_id', 'user_id', 'employee_number', 'is_active', 'deleted_at'];

                if ($tenantId < 1 || ! Schema::hasTable($domainTable) || ! Schema::hasColumns($domainTable, $requiredColumns)) {
                    throw ValidationException::withMessages([$input => ['The account has no supported tenant-scoped record for this identifier.']]);
                }

                $query = DB::table($domainTable)
                    ->where('tenant_id', $tenantId)
                    ->where('is_active', true);

                if ($domainTable === 'shareholders') {
                    $query->where(function ($builder) use ($target): void {
                        $builder->where('user_id', $target->getKey())
                            ->orWhere('representative_user_id', $target->getKey());
                    });
                } else {
                    $query->where('user_id', $target->getKey())->whereNull('deleted_at');
                }

                $records = $query->limit(2)->get(['id']);
                if ($records->count() !== 1) {
                    throw ValidationException::withMessages([$input => ['Exactly one active tenant-scoped record is required before changing this identifier.']]);
                }

                $value = strtoupper(trim((string) $validated[$input]));
                $column = $input;
                $duplicate = DB::table($domainTable)
                    ->where('tenant_id', $tenantId)
                    ->where($column, $value)
                    ->where('id', '<>', $records->first()->id)
                    ->exists();
            }

            if ($duplicate) {
                throw ValidationException::withMessages([$input => ['This domain identifier is already assigned within the tenant.']]);
            }

            $domainChanges[$domainTable] = [
                'id' => $records->first()->id,
                'column' => $column,
                'value' => $value,
            ];
        }

        $status = Password::broker('users')->reset(
            [
                'email' => $email,
                'token' => $validated['token'],
                'password' => $validated['password'],
                'password_confirmation' => $validated['password_confirmation'],
            ],
            function (CoreUser $user, string $password) use ($userChanges, $domainChanges): void {
                DB::transaction(function () use ($user, $password, $userChanges, $domainChanges): void {
                    $user->forceFill(array_merge($userChanges, [
                        'password' => Hash::make($password),
                        'must_change_password' => false,
                        'password_changed_at' => now(),
                    ]))->save();

                    foreach ($domainChanges as $domainTable => $change) {
                        $domainUpdate = [$change['column'] => $change['value']];
                        if (Schema::hasColumn($domainTable, 'updated_at')) {
                            $domainUpdate['updated_at'] = now();
                        }
                        DB::table($domainTable)->where('id', $change['id'])->update($domainUpdate);
                    }

                    app(DeviceSessionService::class)->revokeAllForUser($user, 'temporary_account_recovery');
                    if (method_exists($user, 'recordPasswordChange')) {
                        $user->recordPasswordChange();
                    }
                }, 3);
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            Log::notice('Temporary account recovery token rejected', [
                'email_hash' => hash('sha256', $email),
                'broker_status' => $status,
                'ip' => $request->ip(),
            ]);
            throw ValidationException::withMessages(['token' => [__('passwords.token')]]);
        }

        $changedIdentifiers = array_merge(array_keys($userChanges), array_keys($domainChanges));
        Log::warning('Temporary account recovery completed', [
            'user_id' => $target->getKey(),
            'changed_identifiers' => $changedIdentifiers,
            'ip' => $request->ip(),
        ]);
        app(SecurityEventService::class)->log(
            'account.temporary_recovery.completed',
            ['user_id' => $target->getKey(), 'changed_identifiers' => $changedIdentifiers, 'tenant_id' => $tenantId, 'ip' => $request->ip()],
            'warning',
            'A token-authorized temporary account recovery was completed.',
        );

        return redirect()->route('temporary-account-recovery.complete')
            ->withHeaders($this->privateHeaders());
    }

    public function complete(): Response
    {
        return response()->view('auth.temporary-account-recovery-complete')
            ->withHeaders($this->privateHeaders());
    }

    private function privateHeaders(): array
    {
        return [
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'Pragma' => 'no-cache',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        ];
    }
}
