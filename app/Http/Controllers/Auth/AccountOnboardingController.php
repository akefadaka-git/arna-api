<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User as CoreUser;
use MaaleArna\Arna\Core\Auth\Services\AdaptiveStepUpService;
use MaaleArna\Arna\Core\Auth\Services\DeviceSessionService;
use MaaleArna\Arna\Core\Exceptions\AuthenticationException;
use MaaleArna\Arna\Core\Security\Services\SecurityEventService;

final class AccountOnboardingController extends Controller
{
    private const MAX_BATCH_SIZE = 250;

    /**
     * Read-only preview. Only active, non-deleted accounts are eligible.
     * The acting administrator is always excluded.
     */
    public function preview(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'all_active' => ['sometimes', 'boolean'],
            'user_ids' => ['sometimes', 'array', 'min:1', 'max:'.self::MAX_BATCH_SIZE],
            'user_ids.*' => ['required', 'integer', 'distinct', 'min:1'],
        ]);

        $actor = $this->assertAdministrator($request);
        $ids = ($validated['all_active'] ?? false) === true
            ? CoreUser::query()->where('is_active', true)->where('id', '<>', $actor->getKey())->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all()
            : $this->normalizeIds($validated['user_ids'] ?? []);

        if ($ids === [] || count($ids) > self::MAX_BATCH_SIZE) {
            throw ValidationException::withMessages([
                'user_ids' => ['Select between 1 and '.self::MAX_BATCH_SIZE.' active accounts, or preview all active accounts within the batch limit.'],
            ]);
        }
        $targets = CoreUser::query()
            ->whereIn('id', $ids)
            ->where('is_active', true)
            ->where('id', '<>', $actor->getKey())
            ->get(['id', 'email', 'first_name_am', 'first_name_en']);

        $eligible = [];
        $pending = [];
        foreach ($targets as $target) {
            if ($this->hasUnexpiredRecoveryToken($target->email)) {
                $pending[] = (int) $target->getKey();
                continue;
            }
            $eligible[] = [
                'id' => (int) $target->getKey(),
                'email' => $target->email,
                'name' => $target->name,
            ];
        }

        $foundIds = $targets->pluck('id')->map(fn ($id) => (int) $id)->all();
        $excluded = array_values(array_diff($ids, $foundIds));

        return response()->json([
            'success' => true,
            'data' => [
                'requested_count' => count($ids),
                'eligible_count' => count($eligible),
                'pending_count' => count($pending),
                'excluded_count' => count($excluded),
                'eligible' => $eligible,
                'pending_user_ids' => $pending,
                'excluded_user_ids' => $excluded,
                'maximum_batch_size' => self::MAX_BATCH_SIZE,
                'delivery' => 'administrator_controlled_out_of_band',
            ],
        ]);
    }

    /**
     * Issue one unique, broker-managed token per eligible account.
     * The exact target set is bound to a single-use critical-action grant.
     */
    public function issueBatch(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_BATCH_SIZE],
            'user_ids.*' => ['required', 'integer', 'distinct', 'min:1'],
            'authenticator' => ['required', 'string', 'in:otp,google_authenticator'],
            'code' => ['required', 'string', 'min:6', 'max:64', 'regex:/^[A-Za-z0-9]{6,64}$/'],
            'challenge_token' => ['required_if:authenticator,otp', 'nullable', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/'],
            'knowledge_factor_type' => ['required', 'string', 'in:password,pin'],
            'knowledge_proof' => ['required', 'string', 'max:255'],
        ]);

        $actor = $this->assertAdministrator($request);
        $tenantId = $this->administratorTenant($actor);
        $ids = $this->normalizeIds($validated['user_ids']);
        $context = ['target_user_id' => 'bulk:'.hash('sha256', implode(',', $ids))];

        $stepUp = app(AdaptiveStepUpService::class);
        $grant = $stepUp->verify(
            $actor,
            $tenantId,
            'critical_admin_action',
            $context,
            $validated['authenticator'],
            $validated['code'],
            $validated['challenge_token'] ?? null,
            $validated['knowledge_factor_type'],
            $validated['knowledge_proof'],
        );

        if (! is_string($grant) || ! $stepUp->consumeGrant(
            $actor,
            $tenantId,
            'critical_admin_action',
            $context,
            $grant,
        )) {
            throw new AuthenticationException(
                'A valid target-set-bound, two-factor administrator approval is required.',
                'AUTH_STEP_UP_REQUIRED',
                403,
            );
        }

        $targets = CoreUser::query()
            ->whereIn('id', $ids)
            ->where('is_active', true)
            ->where('id', '<>', $actor->getKey())
            ->orderBy('id')
            ->get();

        $issued = DB::transaction(function () use ($targets): array {
            $items = [];
            foreach ($targets as $target) {
                // Never invalidate a token that may already have been delivered.
                if ($this->hasUnexpiredRecoveryToken($target->email)) {
                    continue;
                }

                $items[] = [
                    'user_id' => (int) $target->getKey(),
                    'email' => $target->email,
                    'recovery_token' => Password::broker('users')->createToken($target),
                ];
            }

            return $items;
        }, 3);

        Log::warning('Administrator issued a bulk password recovery batch', [
            'actor_user_id' => $actor->getKey(),
            'tenant_id' => $tenantId,
            'target_set_hash' => hash('sha256', implode(',', $ids)),
            'issued_count' => count($issued),
            'ip' => $request->ip(),
        ]);
        app(SecurityEventService::class)->log(
            'administrator.password_recovery.batch_issued',
            [
                'user_id' => $actor->getKey(),
                'target_user_ids' => array_column($issued, 'user_id'),
                'tenant_id' => $tenantId,
                'target_set_hash' => hash('sha256', implode(',', $ids)),
                'issued_count' => count($issued),
                'ip' => $request->ip(),
            ],
            'warning',
            'A platform administrator issued one-time recovery credentials for a bounded account batch.',
        );

        return response()->json([
            'success' => true,
            'data' => [
                'items' => $issued,
                'expires_in_minutes' => (int) config('auth.passwords.users.expire', 60),
                'single_use' => true,
                'delivery' => 'administrator_controlled_out_of_band',
                'delivery_notice' => 'Each token is shown once. Verify each recipient independently and deliver through a separately verified secure channel. Do not copy tokens into tickets, chat, email groups, logs or shared files.',
            ],
        ], 200, [
            'Cache-Control' => 'no-store, max-age=0',
            'Pragma' => 'no-cache',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    /**
     * Return only the account fields needed to complete first-login onboarding.
     */
    public function profile(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof CoreUser) {
            throw AuthenticationException::unauthenticated();
        }

        return response()->json([
            'success' => true,
            'data' => [
                'onboarding_required' => (bool) $user->onboarding_required,
                'profile' => $user->only([
                    'first_name_am', 'father_name_am', 'grandfather_name_am',
                    'first_name_en', 'father_name_en', 'grandfather_name_en', 'address',
                ]),
            ],
        ]);
    }

    /**
     * Complete first-login profile onboarding. Existing populated fields
     * are immutable in this flow; phone changes remain subject to the
     * separate verified identity-change process.
     */
    public function completeProfile(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'first_name_am' => ['sometimes', 'nullable', 'string', 'max:100'],
            'father_name_am' => ['sometimes', 'nullable', 'string', 'max:100'],
            'grandfather_name_am' => ['sometimes', 'nullable', 'string', 'max:100'],
            'first_name_en' => ['sometimes', 'nullable', 'string', 'max:100'],
            'father_name_en' => ['sometimes', 'nullable', 'string', 'max:100'],
            'grandfather_name_en' => ['sometimes', 'nullable', 'string', 'max:100'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $user = $request->user();
        if (! $user instanceof CoreUser) {
            throw AuthenticationException::unauthenticated();
        }
        if (! $user->onboarding_required) {
            return response()->json(['success' => true, 'data' => ['onboarding_required' => false]]);
        }

        $fillable = [
            'first_name_am', 'father_name_am', 'grandfather_name_am',
            'first_name_en', 'father_name_en', 'grandfather_name_en', 'address',
        ];
        $updates = [];
        foreach ($fillable as $field) {
            if (array_key_exists($field, $validated)
                && blank($user->{$field})
                && filled($validated[$field])) {
                $updates[$field] = trim((string) $validated[$field]);
            }
        }

        foreach ($updates as $field => $value) {
            $user->{$field} = $value;
        }

        $hasFirstName = filled($user->first_name_am) || filled($user->first_name_en);
        $hasFatherName = filled($user->father_name_am) || filled($user->father_name_en);
        if (! $hasFirstName || ! $hasFatherName) {
            throw ValidationException::withMessages([
                'profile' => ['Provide at least one first-name value and one father-name value in Amharic or English.'],
            ]);
        }

        DB::transaction(function () use ($user): void {
            $user->onboarding_required = false;
            $user->save();

            $person = $user->person;
            if ($person !== null) {
                $personFields = [
                    'first_name_am', 'father_name_am', 'grandfather_name_am',
                    'first_name_en', 'father_name_en', 'grandfather_name_en',
                ];
                foreach ($personFields as $field) {
                    if (blank($person->{$field}) && filled($user->{$field})) {
                        $person->{$field} = $user->{$field};
                    }
                }
                if ($person->isDirty()) {
                    $person->save();
                }
            }
        }, 3);

        Log::info('ARNA first-login profile onboarding completed', [
            'user_id' => $user->getKey(),
            'filled_fields' => array_keys($updates),
            'ip' => $request->ip(),
        ]);
        app(SecurityEventService::class)->log(
            'account.first_login_profile_completed',
            [
                'user_id' => $user->getKey(),
                'filled_fields' => array_keys($updates),
                'ip' => $request->ip(),
            ],
            'info',
            'An account holder completed the required first-login profile fields.',
        );

        return response()->json([
            'success' => true,
            'data' => [
                'onboarding_required' => false,
                'profile' => $user->fresh()->only([
                    'first_name_am', 'father_name_am', 'grandfather_name_am',
                    'first_name_en', 'father_name_en', 'grandfather_name_en', 'address',
                ]),
            ],
        ]);
    }

    private function assertAdministrator(Request $request): CoreUser
    {
        $actor = $request->user();
        if (! $actor instanceof CoreUser || ! $actor->hasRole('super_admin')) {
            throw new AuthenticationException(
                'Platform super-administrator access is required.',
                'AUTH_ROLE_DENIED',
                403,
            );
        }

        return $actor;
    }

    private function administratorTenant(CoreUser $actor): int
    {
        $tenantId = function_exists('arna_tenant_id') ? arna_tenant_id() : null;
        $tenantId = is_numeric($tenantId) && (int) $tenantId > 0
            ? (int) $tenantId
            : (int) ($actor->default_tenant_id ?? 0);

        if ($tenantId < 1 || ! $actor->activeTenants()->where('tenants.id', $tenantId)->exists()) {
            throw new AuthenticationException(
                'A verified administrator tenant context is required.',
                'AUTH_TENANT_CONTEXT_REQUIRED',
                403,
            );
        }

        return $tenantId;
    }

    /** @param array<int, int|string> $ids
     *  @return list<int>
     */
    private function normalizeIds(array $ids): array
    {
        $normalized = array_values(array_unique(array_map('intval', $ids)));
        sort($normalized, SORT_NUMERIC);

        return $normalized;
    }

    private function hasUnexpiredRecoveryToken(string $email): bool
    {
        $table = (string) config('auth.passwords.users.table', 'password_reset_tokens');
        if (! Schema::hasTable($table)) {
            return false;
        }

        $expires = max(1, (int) config('auth.passwords.users.expire', 60));

        return DB::table($table)
            ->where('email', $email)
            ->where('created_at', '>=', now()->subMinutes($expires))
            ->exists();
    }
}
