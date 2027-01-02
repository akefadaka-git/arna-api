<?php

declare(strict_types=1);

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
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


/*
 * Temporary, read-only production login lookup diagnostic.
 *
 * Compares the raw query builder, the ARNA User model (including SoftDeletes),
 * and the exact active-email predicate used by AuthenticationService.
 * It intentionally never selects or emits password hashes, tokens, or secrets.
 * Remove this command after the production lookup divergence is identified.
 */
Artisan::command('arna:diagnose-admin-login-lookup', function (): int {
    $email = (string) config('app.bootstrap_admin_emails.platform_admin', 'admin@maalearna.com.et');

    try {
        $userModel = new User();
        $userConnection = $userModel->getConnection();
        // SQLite is used by the isolated PHPUnit suite; MySQL server
        // metadata is queried only when the active model connection is MySQL.
        $server = $userConnection->getDriverName() === 'mysql'
            ? $userConnection->selectOne(
                'SELECT DATABASE() AS database_name, @@hostname AS mysql_host, @@port AS mysql_port'
            )
            : null;

        $rawRow = $userConnection->table('users')
            ->where('email', $email)
            ->first(['id', 'is_active', 'deleted_at']);

        $eloquentRow = User::query()
            ->where('email', $email)
            ->first(['id', 'is_active', 'deleted_at']);

        // This is the exact lookup predicate currently used by
        // AuthenticationService::login().
        $authenticationRow = User::query()
            ->where('email', $email)
            ->where('is_active', true)
            ->first(['id', 'is_active', 'deleted_at']);

        $this->info('ARNA production admin login lookup diagnostic (read-only)');
        $this->line('default_connection: ' . DB::connection()->getName());
        $this->line('user_model_connection: ' . $userConnection->getName());
        $this->line('user_model_database: ' . $userConnection->getDatabaseName());
        $this->line('mysql_database: ' . (string) ($server->database_name ?? 'unavailable'));
        $this->line('mysql_host: ' . (string) ($server->mysql_host ?? 'unavailable'));
        $this->line('mysql_port: ' . (string) ($server->mysql_port ?? 'unavailable'));
        $this->line('raw_query_found: ' . ($rawRow !== null ? 'yes' : 'no'));
        $this->line('raw_user_id: ' . ($rawRow?->id ?? 'null'));
        $this->line('raw_is_active: ' . ($rawRow === null ? 'n/a' : ((bool) $rawRow->is_active ? 'true' : 'false')));
        $this->line('raw_deleted_at_is_null: ' . ($rawRow === null ? 'n/a' : ($rawRow->deleted_at === null ? 'true' : 'false')));
        $this->line('eloquent_query_found: ' . ($eloquentRow !== null ? 'yes' : 'no'));
        $this->line('eloquent_user_id: ' . ($eloquentRow?->id ?? 'null'));
        $this->line('authentication_lookup_found: ' . ($authenticationRow !== null ? 'yes' : 'no'));
        $this->line('authentication_user_id: ' . ($authenticationRow?->id ?? 'null'));
        $this->comment('No user credentials, password hashes, tokens, or email addresses were emitted.');

        return self::SUCCESS;
    } catch (\Throwable $exception) {
        $this->error('Diagnostic failed (' . class_basename($exception) . '). Details were intentionally suppressed.');

        return self::FAILURE;
    }
})->purpose('Read-only comparison of the production admin login lookup across query builder and Eloquent');


/*
 * Temporary read-only resolver diagnostic for the production admin identity.
 * It compares the canonical tenant-safe resolver with the active-membership
 * relation and emits identifiers only as booleans/IDs, never as raw values.
 */
Artisan::command('arna:diagnose-login-resolver {identifier? : Login identifier; defaults to the production admin email} {--tenant= : Explicit tenant ID}', function (): int {
    $identifier = trim((string) ($this->argument('identifier') ?: config('app.bootstrap_admin_emails.platform_admin', 'admin@maalearna.com.et')));
    $tenantOption = $this->option('tenant');
    $tenantId = $tenantOption === null || $tenantOption === '' ? null : filter_var($tenantOption, FILTER_VALIDATE_INT);

    if ($identifier === '' || strlen($identifier) > 255 || ($tenantOption !== null && $tenantId === false)) {
        $this->error('Invalid diagnostic input. No data was changed.');
        return self::INVALID;
    }

    try {
        $resolution = app(\MaaleArna\Arna\Core\Auth\Services\LoginIdentifierResolver::class)
            ->resolve($identifier, $tenantId === false ? null : $tenantId);

        $this->info('ARNA login identifier resolver diagnostic (read-only)');
        $this->line('identifier_supplied: yes');
        $this->line('requested_tenant_id: ' . ($tenantId === null ? 'none' : (string) $tenantId));
        $this->line('resolver_found: ' . (is_array($resolution) ? 'yes' : 'no'));
        $this->line('resolved_user_id: ' . (is_array($resolution) ? (string) $resolution['user']->getKey() : 'null'));
        $this->line('resolved_tenant_id: ' . (is_array($resolution) ? (string) $resolution['tenant_id'] : 'null'));

        if (is_array($resolution)) {
            $user = $resolution['user'];
            $resolvedTenantId = (int) $resolution['tenant_id'];
            $this->line('resolved_user_active: ' . ($user->is_active ? 'true' : 'false'));
            $this->line('active_tenant_exists: ' . (\MaaleArna\Arna\Core\Tenancy\Models\Tenant::query()
                ->whereKey($resolvedTenantId)->where('is_active', true)->exists() ? 'yes' : 'no'));
            $this->line('active_membership_exists: ' . ($user->activeTenants()
                ->where('tenants.id', $resolvedTenantId)->exists() ? 'yes' : 'no'));
            $this->line('default_tenant_matches: ' . ((int) $user->default_tenant_id === $resolvedTenantId ? 'yes' : 'no'));
        }

        $this->comment('No identifier value, password, password hash, token, or secret was emitted.');
        return self::SUCCESS;
    } catch (\Throwable $exception) {
        $this->error('Resolver diagnostic failed (' . class_basename($exception) . '). Details were intentionally suppressed.');
        return self::FAILURE;
    }
})->purpose('Read-only check of tenant-safe login identifier resolution for production troubleshooting');

/*
 * Safe administrator password recovery entry point. This command requests
 * the existing single-use, expiring password-reset notification; it never
 * accepts or prints a password and never writes credentials directly.
 */
Artisan::command('arna:request-admin-password-reset {--email= : Target account email} {--show-link : Print a one-time reset URL instead of sending email}', function (): int {
    $emailOption = trim((string) $this->option('email'));
    $email = strtolower($emailOption !== '' ? $emailOption : (string) config('app.bootstrap_admin_emails.platform_admin', 'admin@maalearna.com.et'));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
        $this->error('A valid target email is required. No account was changed.');
        return self::INVALID;
    }

    $user = User::query()->where('email', $email)->where('is_active', true)->first(['id', 'email']);
    if ($user === null) {
        $this->error('No eligible active account was found. No account was changed.');
        return self::FAILURE;
    }

    // Identify the bootstrap platform administrator by its immutable RBAC
    // assignment, not by a mutable email address. The administrator's email
    // may legitimately change during account recovery.
    $platformAdmins = User::query()
        ->where('is_active', true)
        ->whereHas('roles', function ($query): void {
            $query->where('slug', 'platform_admin')
                ->where('scope', 'platform')
                ->whereNull('tenant_id')
                ->where('is_active', true);
        })
        ->limit(2)
        ->get(['id', 'last_login_at', 'password_changed_at']);

    if ($platformAdmins->count() !== 1) {
        $this->error('Exactly one active platform administrator must be assigned the platform_admin role. No recovery token was created.');
        return self::FAILURE;
    }

    $bootstrapAdmin = $platformAdmins->first();

    // The bootstrap administrator may recover its own account regardless of
    // its current email. Recovery tokens for other accounts remain blocked
    // until the administrator signs in after the latest password change.
    if ((int) $user->getKey() !== (int) $bootstrapAdmin->getKey()) {
        $lastLogin = $bootstrapAdmin->last_login_at ? strtotime((string) $bootstrapAdmin->last_login_at) : false;
        $passwordChanged = $bootstrapAdmin->password_changed_at ? strtotime((string) $bootstrapAdmin->password_changed_at) : false;
        if ($lastLogin === false || $passwordChanged === false || $lastLogin < $passwordChanged) {
            $this->error('Stage one is incomplete. The platform administrator must complete a successful sign-in after its latest password recovery before other accounts can be recovered.');
            return self::FAILURE;
        }
    }

    if ((bool) $this->option('show-link')) {
        if (! config('app.temporary_account_recovery_enabled', false)) {
            $this->error('Temporary account recovery is disabled. Enable ARNA_ENABLE_TEMPORARY_ACCOUNT_RECOVERY only for an explicitly approved, time-bounded recovery operation. No token was generated.');
            return self::FAILURE;
        }

        try {
            // Laravel stores only a hash of this broker token and enforces the
            // configured expiry and one-time use when the reset is completed.
            $apiUrl = rtrim((string) config('app.url', ''), '/');
            $apiParts = $apiUrl === '' ? false : parse_url($apiUrl);
            $apiPath = is_array($apiParts) ? (string) ($apiParts['path'] ?? '') : '';
            $validApiUrl = is_array($apiParts)
                && strtolower((string) ($apiParts['scheme'] ?? '')) === 'https'
                && strtolower((string) ($apiParts['host'] ?? '')) === 'api.maalearna.com.et'
                && ! isset($apiParts['user'])
                && ! isset($apiParts['pass'])
                && ! isset($apiParts['query'])
                && ! isset($apiParts['fragment'])
                && ($apiPath === '' || $apiPath === '/');
            if (! $validApiUrl) {
                $this->error('APP_URL must be exactly https://api.maalearna.com.et for this temporary recovery page. No recovery link was generated.');
                return self::FAILURE;
            }
            $token = Password::broker('users')->createToken($user);
            $resetUrl = $apiUrl . '/temporary-account-recovery?' . http_build_query(
                ['token' => $token, 'email' => $email],
                '',
                '&',
                PHP_QUERY_RFC3986,
            );
        } catch (\Throwable $exception) {
            report($exception);
            $this->error('The reset URL could not be generated. No password was changed.');
            return self::FAILURE;
        }

        $this->warn('Treat this one-time reset URL as a secret. Anyone with it may reset this account password.');
        $this->line($resetUrl);
        $this->comment('The password is unchanged. The token expires according to Laravel password-broker configuration and can be used once.');
        return self::SUCCESS;
    }

    $status = Password::sendResetLink(['email' => $email]);
    if ($status === Password::RESET_LINK_SENT) {
        $this->info('Laravel processed the password recovery notification. Email delivery is not confirmed; no password was changed.');
        return self::SUCCESS;
    }

    if ($status === Password::RESET_THROTTLED) {
        $this->warn('A password recovery request was recently processed. Wait for the configured throttle window; no password was changed.');
        return self::SUCCESS;
    }

    $this->error('The password recovery request could not be completed (' . (string) $status . '). No password was changed.');
    return self::FAILURE;
})->purpose('Send or explicitly display a single-use password recovery link for an active administrator account');


/*
 * Monitoring executor is deliberately manually invocable in this release.
 * No schedule entry is registered until the production cadence/operations
 * gate is explicitly approved.
 */
Artisan::command('arna:monitoring:run-due {--limit=25 : Maximum tenant configurations to claim}', function (\App\Services\Monitoring\MonitoringExecutor $executor): int {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
    if ($limit === false || $limit < 1 || $limit > 100) {
        $this->error('Limit must be between 1 and 100. No checks were claimed.');
        return self::INVALID;
    }

    $result = $executor->runDue($limit);
    $this->info(sprintf(
        'Monitoring executor: %d claimed, %d completed, %d stale results discarded.',
        $result['claimed'],
        $result['completed'],
        $result['discarded_stale'],
    ));

    return self::SUCCESS;
})->purpose('Run due tenant monitoring checks using the registered probe allowlist');
// Provider health monitoring is opt-in per integration; queue workers execute probes.
Schedule::command('provider-health:dispatch-due')->everyMinute()->withoutOverlapping();
Schedule::command('provider-health:mark-stale')->everyMinute()->withoutOverlapping();
