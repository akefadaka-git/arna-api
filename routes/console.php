<?php

declare(strict_types=1);

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Database\Seeders\Data\BootstrapUsers;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Audit\Models\AuditLog;
use MaaleArna\Arna\Core\Domains\PublicContent\Models\CorporateSitePage;
use MaaleArna\Arna\Core\Domains\Documents\Services\DocumentEvidenceCaptureReconciler;
use MaaleArna\Arna\Core\Calendar\Services\CalendarReminderDispatcher;
use MaaleArna\Arna\Core\Notifications\Services\NotificationService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Models\TenantMembership;

/*
|--------------------------------------------------------------------------
| ARNA Console Routes
|--------------------------------------------------------------------------
|
| Loaded by the console kernel AFTER every service provider registered in
| bootstrap/providers.php has been registered and booted.
|
| Responsibilities:
|
|   1. Closure commands (via the Artisan facade).
|
|   2. Scheduled task declarations (via the Schedule facade).
|
| Class-based commands that live outside app/Console/Commands/ are NOT
| registered here. They are registered by their owning domain provider
| via `$this->commands([...])` in the provider's boot() method. See
| `LoanServiceProvider::boot()` for the Loan domain's two commands.
|
| -----------------------------------------------------------------------------
| Phase 2C C.4 — Loan domain scheduled tasks
| -----------------------------------------------------------------------------
|
| The Loan domain's two scheduled commands are registered by
| LoanServiceProvider::boot(). This file only schedules them.
|
|   loan:accrue-interest    AccrueInterestCommand  (A.87)
|   loan:detect-arrears     DetectArrearsCommand   (A.88)
|
| Both run daily. The schedule cadence is not the accrual cadence: the
| frozen Phase 2C fiscal model is ONE interest accrual per installment
| and ONE penalty per installment. See each command's class docblock.
|
| If scheduling is not yet wanted, delete the two `Schedule::command`
| lines below. The commands remain registered and manually invocable.
|
*/

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('arna:bootstrap-password {username=superadmin}', function (string $username): int {
    if (! $this->input->isInteractive()) {
        $this->error('Run this command from an interactive server terminal.');
        return 1;
    }

    $accounts = [
        BootstrapUsers::SUPER_ADMIN['username'] => BootstrapUsers::SUPER_ADMIN,
        BootstrapUsers::PLATFORM_ADMIN['username'] => BootstrapUsers::PLATFORM_ADMIN,
    ];
    if (! isset($accounts[$username])) {
        $this->error('Only a seeded bootstrap administrator can be initialized by this command.');
        return 1;
    }

    if (! Schema::hasColumn('users', 'password_changed_at') || ! Schema::hasColumn('users', 'last_login_at')) {
        $this->error('The authentication schema is incomplete. Run the approved database migration process first.');
        return 1;
    }

    $account = $accounts[$username];
    $user = User::query()
        ->where('username', $username)
        ->where('email', $account['email'])
        ->where('is_active', true)
        ->first();

    if (! $user) {
        $this->error('The seeded bootstrap account does not exist or is inactive. Verify the approved first-install seeding step.');
        return 1;
    }

    if ($user->last_login_at !== null || $user->password_changed_at !== null) {
        $this->error('This bootstrap account has already completed its one-time password initialization.');
        return 1;
    }

    if (
        ! $user->default_tenant_id
        || ! TenantMembership::query()
            ->where('tenant_id', (int) $user->default_tenant_id)
            ->where('user_id', (int) $user->id)
            ->where('status', TenantMembership::STATUS_ACTIVE)
            ->exists()
    ) {
        $this->error('The bootstrap account has no active membership in its default tenant.');
        return 1;
    }

    $password = $this->secret('New password (hidden)');
    $confirmation = $this->secret('Confirm password (hidden)');
    if (! is_string($password) || $password === '' || ! is_string($confirmation) || $password !== $confirmation) {
        $this->error('The password confirmation did not match. No changes were made.');
        return 1;
    }

    $validator = Validator::make(
        ['password' => $password],
        ['password' => ['required', 'string', PasswordRule::min(12)->letters()->mixedCase()->numbers()->symbols()]],
    );
    if ($validator->fails()) {
        foreach ($validator->errors()->all() as $message) {
            $this->error($message);
        }
        unset($password, $confirmation);
        return 1;
    }

    try {
        DB::transaction(function () use ($user, $password): void {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->first();
            if (! $locked || $locked->last_login_at !== null || $locked->password_changed_at !== null) {
                throw new RuntimeException('Bootstrap account is no longer eligible for one-time initialization.');
            }

            DB::table('users')->where('id', $locked->id)->update([
                'password' => Hash::make($password),
                'password_changed_at' => now(),
                'remember_token' => null,
                'updated_at' => now(),
            ]);
            $locked->tokens()->delete();

            if (Schema::hasTable('sessions') && Schema::hasColumn('sessions', 'user_id')) {
                DB::table('sessions')->where('user_id', $locked->id)->delete();
            }
        });
    } catch (Throwable $exception) {
        Log::warning('Bootstrap administrator password initialization failed.', [
            'user_id' => (int) $user->id,
            'username' => $username,
            'exception_class' => $exception::class,
        ]);
        $this->error('Password initialization failed. Check the server log; no password was logged.');
        unset($password, $confirmation);
        return 1;
    }

    Log::notice('Bootstrap administrator password initialized through interactive CLI.', [
        'user_id' => (int) $user->id,
        'username' => $username,
    ]);
    $this->info('Password initialized. Sign in using the username or email and the password just set. The password was not printed or logged.');
    unset($password, $confirmation);

    return 0;
})->purpose('Initialize a fresh bootstrap administrator password once without email delivery');



Artisan::command('governance:expire-proxy-authorizations', function (): int {
    $expiredCount = 0;
    $ids = DB::table('governance_proxy_authorizations')
        ->where('status', 'approved')
        ->whereNotNull('effective_until')
        ->whereDate('effective_until', '<', now()->toDateString())
        ->orderBy('id')
        ->limit(500)
        ->pluck('id');

    foreach ($ids as $id) {
        $record = DB::transaction(function () use ($id): ?object {
            $authorization = DB::table('governance_proxy_authorizations')
                ->where('id', $id)
                ->lockForUpdate()
                ->first();
            if (!$authorization || $authorization->status !== 'approved'
                || !$authorization->effective_until
                || $authorization->effective_until >= now()->toDateString()) {
                return null;
            }

            DB::table('governance_proxy_authorizations')->where('id', $id)->update([
                'status' => 'expired',
                'updated_at' => now(),
            ]);
            DB::table('governance_meeting_proxies')
                ->where('authorization_id', $id)
                ->where('status', 'approved')
                ->update(['status' => 'expired', 'updated_at' => now()]);
            DB::table('governance_proxy_events')->insert([
                'tenant_id' => $authorization->tenant_id,
                'authorization_id' => $authorization->id,
                'actor_id' => null,
                'event_type' => 'expired',
                'from_status' => 'approved',
                'to_status' => 'expired',
                'payload' => json_encode(['reason' => 'effective_until elapsed'], JSON_THROW_ON_ERROR),
                'occurred_at' => now(),
            ]);
            return $authorization;
        });

        if (!$record) {
            continue;
        }

        $tenant = Tenant::query()->find($record->tenant_id);
        $shareholder = DB::table('shareholders')->where('tenant_id', $record->tenant_id)
            ->where('id', $record->shareholder_id)->first(['user_id', 'representative_user_id']);
        if ($tenant && $shareholder) {
            $recipientIds = array_values(array_unique(array_filter([
                (int) ($shareholder->user_id ?? 0),
                (int) ($shareholder->representative_user_id ?? 0),
            ])));
            $activeIds = TenantMembership::query()->where('tenant_id', $record->tenant_id)
                ->whereIn('user_id', $recipientIds)
                ->where('status', TenantMembership::STATUS_ACTIVE)
                ->pluck('user_id');
            $recipients = User::query()->whereIn('id', $activeIds)->where('is_active', true)->get();
            if ($recipients->isNotEmpty()) {
                try {
                    app(NotificationService::class)->publish($tenant, $recipients->all(), [
                        'event_key' => 'governance.proxy.expired',
                        'category' => 'governance',
                        'priority' => 'normal',
                        'title' => ['am' => 'የውክልና ጊዜ አብቅቷል', 'en' => 'Proxy authorization expired'],
                        'body' => ['am' => 'የውክልና ፈቃዱ የሚያበቃበት ቀን አልፏል።', 'en' => 'The proxy authorization has reached its expiry date.'],
                        'action_route_name' => 'portal-my-proxies',
                        'resource_ref' => ['type' => 'proxy_authorization', 'id' => (int) $record->id],
                        'dedupe_key' => 'governance.proxy.expired:' . $record->id,
                    ]);
                } catch (\Throwable $exception) {
                    report($exception);
                }
            }
        }
        $expiredCount++;
    }

    $this->info("Expired {$expiredCount} proxy authorization(s).");
    return 0;
})->purpose('Expire proxy authorizations after their effective-until date');

Schedule::command('governance:expire-proxy-authorizations')->everyMinute()->withoutOverlapping();

Schedule::command('loan:accrue-interest')->daily();
Schedule::command('loan:detect-arrears')->daily();
Schedule::command('public-content:publish-scheduled')->everyMinute()->withoutOverlapping();
Schedule::command('corporate-site:publish-scheduled')->everyMinute()->withoutOverlapping();

Artisan::command('corporate-site:publish-scheduled', function (): int {
    $published = DB::transaction(function (): int {
        $pages = CorporateSitePage::query()
            ->where('status', 'scheduled')
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '<=', now())
            ->orderBy('id')
            ->lockForUpdate()
            ->limit(100)
            ->get();

        foreach ($pages as $page) {
            $old = ['status' => $page->status, 'version' => $page->version];
            $page->status = 'published';
            $page->published_at = now();
            $page->version++;
            $page->save();

            AuditLog::create([
                'user_id' => null,
                'tenant_id' => null,
                'action' => 'corporate_site_page.scheduled_publish',
                'resource_type' => 'corporate_site_page',
                'resource_id' => (string) $page->id,
                'old_values' => $old,
                'new_values' => ['status' => 'published', 'version' => $page->version],
                'ip_address' => null,
                'user_agent' => null,
                'request_id' => null,
                'metadata' => ['public_id' => $page->public_id],
            ]);
        }

        return $pages->count();
    });

    $this->info("Published {$published} scheduled corporate page(s).");
    return 0;
})->purpose('Publish approved corporate pages whose schedule time has arrived');


/*
 * P0.9 incident response: rotate only accounts whose stored password hash
 * matches the compromised legacy bootstrap credential. The secret is supplied
 * at runtime through ARNA_COMPROMISED_BOOTSTRAP_PASSWORD and is never emitted.
 * Dry-run is the default; --apply is required to rotate and revoke API tokens.
 */
Artisan::command('arna:rotate-compromised-bootstrap-credentials {--apply : Rotate matching credentials and revoke their API tokens}', function (): int {
    $compromisedPassword = getenv('ARNA_COMPROMISED_BOOTSTRAP_PASSWORD');

    if (!is_string($compromisedPassword) || $compromisedPassword === '') {
        $this->error('ARNA_COMPROMISED_BOOTSTRAP_PASSWORD must be set in the process environment.');
        return 1;
    }

    $apply = (bool) $this->option('apply');
    $matches = 0;
    $rotated = 0;
    $tokensRevoked = 0;
    $hasPasswordChangedAt = Schema::hasColumn('users', 'password_changed_at');
    $hasPersonalAccessTokens = Schema::hasTable('personal_access_tokens');
    $sessionsRevoked = 0;
    $sessionDriver = (string) config('session.driver');
    $sessionTable = (string) config('session.table', 'sessions');
    $userConnection = (new User())->getConnection();
    $sessionConnection = DB::connection(config('session.connection'));

    // Browser-session revocation is supported only for Laravel's database
    // session driver. Validate the complete target before changing any account.
    if ($apply) {
        if ($sessionDriver !== 'database') {
            $this->error("Cannot apply credential rotation: session driver [{$sessionDriver}] is not database-backed; no accounts or tokens were changed.");
            return 1;
        }

        if ($sessionConnection->getName() !== $userConnection->getName()) {
            $this->error('Cannot apply credential rotation: session and user records use different database connections; no accounts or tokens were changed.');
            return 1;
        }

        $sessionSchema = Schema::connection($sessionConnection->getName());
        if (!$sessionSchema->hasTable($sessionTable) || !$sessionSchema->hasColumn($sessionTable, 'user_id')) {
            $this->error("Cannot apply credential rotation: configured session table [{$sessionTable}] is missing or has no user_id column; no accounts or tokens were changed.");
            return 1;
        }
    }

    User::query()->select(['id', 'password'])->chunkById(200, function ($users) use (
        $compromisedPassword,
        $apply,
        &$matches,
        &$rotated,
        &$tokensRevoked,
        &$sessionsRevoked,
        $hasPasswordChangedAt,
        $hasPersonalAccessTokens,
        $sessionTable,
        $userConnection,
    ): void {
        foreach ($users as $candidate) {
            if (!Hash::check($compromisedPassword, (string) $candidate->password)) {
                continue;
            }

            $matches++;
            if (!$apply) {
                continue;
            }

            // Re-read and lock the account inside the same transaction as the
            // rotation. A concurrent password reset must not be overwritten.
            $userConnection->transaction(function () use (
                $candidate,
                $compromisedPassword,
                $hasPasswordChangedAt,
                $hasPersonalAccessTokens,
                $sessionTable,
                $userConnection,
                &$rotated,
                &$tokensRevoked,
                &$sessionsRevoked,
            ): void {
                $user = User::query()
                    ->whereKey($candidate->getKey())
                    ->lockForUpdate()
                    ->first(['id', 'password']);

                if ($user === null || !Hash::check($compromisedPassword, (string) $user->password)) {
                    return;
                }

                $user->password = Hash::make(Str::random(64));
                $user->remember_token = Str::random(60);
                if ($hasPasswordChangedAt) {
                    $user->password_changed_at = null;
                }
                $user->save();
                $rotated++;

                if ($hasPersonalAccessTokens) {
                    $tokensRevoked += $userConnection->table('personal_access_tokens')
                        ->where('tokenable_type', $user->getMorphClass())
                        ->where('tokenable_id', $user->getKey())
                        ->delete();
                }

                $sessionsRevoked += $userConnection->table($sessionTable)
                    ->where('user_id', $user->getKey())
                    ->delete();
            });
        }
    });

    if (!$apply) {
        $this->info("Dry run complete: {$matches} account(s) match the compromised credential. No accounts or tokens were changed.");
        $this->comment('Re-run with --apply after confirming the target environment and recovery-email readiness.');
        return 0;
    }

    $this->info("Rotation complete: {$rotated} account(s) rotated; {$tokensRevoked} personal access token(s) revoked; {$sessionsRevoked} browser session(s) invalidated.");
    $this->comment('Affected users must establish a new password through the normal password-reset flow.');
    return 0;
})->purpose('Rotate accounts matching the compromised legacy bootstrap credential and revoke their API tokens');

/*
 * Documents evidence reconciliation is dry-run by default. Filesystem
 * deletion requires the explicit --apply option and is limited to durable
 * capture intents; legacy/untracked objects are never scanned or deleted.
 */
Artisan::command('arna:documents:reconcile-evidence-captures {--apply : Claim and delete verified expired unreferenced captures} {--limit=100 : Maximum intents to inspect} {--grace-minutes=1440 : Minimum age before cleanup}', function (): int {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
    $graceMinutes = filter_var($this->option('grace-minutes'), FILTER_VALIDATE_INT);
    if ($limit === false || $limit < 1 || $limit > 500 || $graceMinutes === false || $graceMinutes < 60 || $graceMinutes > 43200) {
        $this->error('Limit must be 1–500 and grace-minutes must be 60–43200. No evidence objects were changed.');
        return 1;
    }

    $apply = (bool) $this->option('apply');
    $result = app(DocumentEvidenceCaptureReconciler::class)->run($limit, $graceMinutes, $apply);
    $this->info(($apply ? 'Applied' : 'Dry run') . ': ' . json_encode($result, JSON_THROW_ON_ERROR));
    if (! $apply) {
        $this->comment('No filesystem objects were deleted. Use --apply only after reviewing the candidate counts.');
    }

    return $result['failed'] > 0 ? 1 : 0;
})->purpose('Safely reconcile expired, unreferenced Documents evidence captures');



Artisan::command('calendar:dispatch-reminders {--limit=100}', function (CalendarReminderDispatcher $dispatcher): int {
    $result = $dispatcher->dispatch((int) $this->option('limit'));
    $this->info(sprintf(
        'Calendar reminders: %d delivered, %d skipped, %d retried, %d failed.',
        $result['delivered'], $result['skipped'], $result['retried'], $result['failed'],
    ));

    return $result['failed'] > 0 ? 1 : 0;
})->purpose('Dispatch due tenant-scoped Calendar reminder notifications');

Schedule::command('calendar:dispatch-reminders --limit=100')->everyMinute()->withoutOverlapping();
