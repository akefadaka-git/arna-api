<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use MaaleArna\Arna\Core\Auth\Models\User as CoreUser;
use MaaleArna\Arna\Core\Auth\Services\DeviceSessionService;

final class AccountPasswordController extends Controller
{
    /**
     * Change a normal account password and revoke every existing session.
     * First-login password replacement remains a separate endpoint.
     */
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'min:6', 'confirmed', 'different:current_password'],
            'password_confirmation' => ['required', 'string', 'min:6'],
        ]);

        $user = $request->user();
        if (! $user instanceof CoreUser) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'AUTH_UNAUTHENTICATED', 'message' => 'Authentication is required.'],
            ], 401);
        }

        if (! Hash::check($validated['current_password'], (string) $user->password)) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'AUTH_INVALID_CREDENTIALS', 'message' => 'The current password is incorrect.'],
            ], 422);
        }

        $sessionDriver = (string) config('session.driver');
        $sessionTable = (string) config('session.table', 'sessions');
        $userConnection = $user->getConnection();
        $sessionConnection = DB::connection(config('session.connection'));

        if ($sessionDriver !== 'database' || $sessionConnection->getName() !== $userConnection->getName()) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'AUTH_SESSION_REVOCATION_UNAVAILABLE', 'message' => 'Secure password changes require database-backed sessions on the account database.'],
            ], 503);
        }

        $sessionSchema = Schema::connection($sessionConnection->getName());
        if (! $sessionSchema->hasTable($sessionTable) || ! $sessionSchema->hasColumn($sessionTable, 'user_id')) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'AUTH_SESSION_REVOCATION_UNAVAILABLE', 'message' => 'The session store is not ready for secure password changes.'],
            ], 503);
        }

        $userConnection->transaction(function () use ($user, $validated): void {
            $locked = CoreUser::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            if (! Hash::check($validated['current_password'], (string) $locked->password)) {
                abort(409, 'The account password changed during this request. Sign in again.');
            }

            $locked->forceFill([
                'password' => Hash::make($validated['password']),
                'password_changed_at' => now(),
                'remember_token' => Str::random(60),
            ])->save();

            app(DeviceSessionService::class)->revokeAllForUser($locked, 'account_password_change');
        }, 3);

        return response()->json([
            'success' => true,
            'message' => 'Password updated. Sign in again using your new password.',
            'data' => ['password_updated' => true, 'login_required' => true],
        ]);
    }
}
