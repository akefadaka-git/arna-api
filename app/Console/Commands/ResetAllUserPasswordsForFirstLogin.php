<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use MaaleArna\Arna\Core\Auth\Models\User;

final class ResetAllUserPasswordsForFirstLogin extends Command
{
    protected $signature = 'arna:users:reset-passwords-for-first-login
                            {--apply : Apply the reset; without this option the command is a dry run} {--force : Skip the interactive confirmation for Plesk scheduled-task execution}';

    protected $description = 'Set a one-time temporary password for every non-deleted user and require a change at next login';

    public function handle(): int
    {
        $password = (string) config('arna_security.initial_temporary_password', '');

        if (strlen($password) < 6) {
            $this->error('Set ARNA_INITIAL_TEMP_PASSWORD in the protected Plesk environment to a value of at least 6 characters. No accounts were changed.');
            return self::FAILURE;
        }

        if (! Schema::hasColumn('users', 'must_change_password')
            || ! Schema::hasTable('personal_access_tokens')
            || ! Schema::hasTable('password_reset_tokens')) {
            $this->error('Required migration or authentication tables are missing. No accounts were changed.');
            return self::FAILURE;
        }

        $sessionDriver = (string) config('session.driver');
        $sessionTable = (string) config('session.table', 'sessions');
        $userConnection = (new User())->getConnection();
        $sessionConnection = DB::connection(config('session.connection'));

        if ($sessionDriver !== 'database'
            || $sessionConnection->getName() !== $userConnection->getName()
            || ! Schema::connection($userConnection->getName())->hasTable($sessionTable)
            || ! Schema::connection($userConnection->getName())->hasColumn($sessionTable, 'user_id')) {
            $this->error('The configured database session store cannot be safely revoked on the user database. No accounts were changed.');
            return self::FAILURE;
        }

        $count = User::query()->whereNull('deleted_at')->count();

        if (! $this->option('apply')) {
            $this->info("Dry run: {$count} non-deleted account(s) will receive a temporary password; existing tokens and browser sessions will be revoked. No changes made.");
            $this->comment('After verifying the target database and notifying users, run this command with --apply.');
            return self::SUCCESS;
        }

        if (! $this->option('force')
            && ! $this->confirm("This will replace passwords for {$count} user account(s) and revoke all their sessions. Continue?", false)) {
            $this->warn('Cancelled. No accounts were changed.');
            return self::FAILURE;
        }

        $hash = Hash::make($password);
        $rotated = 0;
        $tokensRevoked = 0;
        $sessionsRevoked = 0;
        $resetTokensDeleted = 0;

        $userConnection->transaction(function () use (
            $hash,
            $sessionTable,
            $userConnection,
            &$rotated,
            &$tokensRevoked,
            &$sessionsRevoked,
            &$resetTokensDeleted,
        ): void {
            User::query()->whereNull('deleted_at')->orderBy('id')->chunkById(200, function ($users) use (
                $hash,
                $sessionTable,
                $userConnection,
                &$rotated,
                &$tokensRevoked,
                &$sessionsRevoked,
                &$resetTokensDeleted,
            ): void {
                foreach ($users as $candidate) {
                    $user = User::query()->whereKey($candidate->getKey())->lockForUpdate()->first();
                    if ($user === null || $user->deleted_at !== null) {
                        continue;
                    }

                    $user->forceFill([
                        'password' => $hash,
                        'must_change_password' => true,
                        'password_changed_at' => null,
                        'remember_token' => Str::random(60),
                    ])->save();

                    $tokensRevoked += $userConnection->table('personal_access_tokens')
                        ->where('tokenable_type', $user->getMorphClass())
                        ->where('tokenable_id', $user->getKey())
                        ->count();

                    $sessionsRevoked += $userConnection->table($sessionTable)
                        ->where('user_id', $user->getKey())
                        ->count();

                    app(\MaaleArna\Arna\Core\Auth\Services\DeviceSessionService::class)
                        ->revokeAllForUser($user, 'first_login_password_reset');

                    $resetTokensDeleted += $userConnection->table('password_reset_tokens')
                        ->where('email', $user->email)
                        ->delete();

                    $rotated++;
                }
            });
        });

        $this->info("Completed: {$rotated} account(s) updated; {$tokensRevoked} API token(s) revoked; {$sessionsRevoked} browser session(s) revoked; {$resetTokensDeleted} reset token(s) invalidated.");
        $this->comment('The temporary password is never printed. Remove ARNA_INITIAL_TEMP_PASSWORD from Plesk after the operation.');
        return self::SUCCESS;
    }
}
