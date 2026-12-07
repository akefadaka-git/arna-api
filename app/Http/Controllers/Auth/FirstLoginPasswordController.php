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
use MaaleArna\Arna\Core\Auth\Models\User;

final class FirstLoginPasswordController extends Controller
{
    public function change(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['success' => false, 'error' => [
                'code' => 'AUTH_UNAUTHENTICATED',
                'message' => 'Authentication is required.',
            ]], 401);
        }

        $validated = $request->validate([
            'current_password' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'min:12', 'confirmed', 'different:current_password'],
            'password_confirmation' => ['required', 'string', 'min:12'],
        ]);

        if (! Hash::check($validated['current_password'], (string) $user->password)) {
            return response()->json(['success' => false, 'error' => [
                'code' => 'AUTH_INVALID_CREDENTIALS',
                'message' => 'The temporary password is incorrect.',
            ]], 422);
        }

        if (! (bool) $user->must_change_password) {
            return response()->json(['success' => false, 'error' => [
                'code' => 'AUTH_PASSWORD_CHANGE_NOT_REQUIRED',
                'message' => 'This account does not require a first-login password change.',
            ]], 409);
        }

        $sessionDriver = (string) config('session.driver');
        $sessionTable = (string) config('session.table', 'sessions');
        $connection = $user->getConnection();
        $sessionConnection = DB::connection(config('session.connection'));

        if ($sessionDriver !== 'database'
            || $sessionConnection->getName() !== $connection->getName()) {
            return response()->json(['success' => false, 'error' => [
                'code' => 'AUTH_SESSION_REVOCATION_UNAVAILABLE',
                'message' => 'Database-backed sessions on the user database are required for secure password replacement.',
            ]], 503);
        }

        $sessionSchema = Schema::connection($sessionConnection->getName());
        if (! $sessionSchema->hasTable($sessionTable) || ! $sessionSchema->hasColumn($sessionTable, 'user_id')) {
            return response()->json(['success' => false, 'error' => [
                'code' => 'AUTH_SESSION_REVOCATION_UNAVAILABLE',
                'message' => 'The session store is not ready for secure password replacement.',
            ]], 503);
        }

        $connection->transaction(function () use ($user, $validated, $connection, $sessionDriver, $sessionTable): void {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            if (! (bool) $locked->must_change_password
                || ! Hash::check($validated['current_password'], (string) $locked->password)) {
                abort(409, 'The account password state changed; sign in again.');
            }

            $locked->forceFill([
                'password' => Hash::make($validated['password']),
                'must_change_password' => false,
                'password_changed_at' => now(),
                'remember_token' => Str::random(60),
            ])->save();

            if ($connection->getSchemaBuilder()->hasTable('personal_access_tokens')) {
                $connection->table('personal_access_tokens')
                    ->where('tokenable_type', $locked->getMorphClass())
                    ->where('tokenable_id', $locked->getKey())
                    ->delete();
            }

            if ($sessionDriver === 'database') {
                $connection->table($sessionTable)->where('user_id', $locked->getKey())->delete();
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Password updated. Sign in again using your new password.',
            'data' => ['must_change_password' => false, 'login_required' => true],
        ]);
    }
}
