<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\ArnaCoreSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use MaaleArna\Arna\Core\Domains\Finance\Database\Seeders\FinanceChartOfAccountsSeeder;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use Database\Seeders\RolePermissionSeeder;
use Tests\TestCase;

final class ArnaBaselineSeederTest extends TestCase
{
    public function test_default_seeder_initializes_all_registered_production_data_and_is_repeatable(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('This integration test requires the disposable MySQL clean-install database.');
        }

        // Reuse a bootstrap identity created by the test harness when present.
        // A stable username/email match must resolve to one row; ambiguous identities
        // are a fixture failure rather than a duplicate insert or silent account merge.
        $legacyEmail = 'superadmin@maalearna.com.et';
        $legacySuperAdminPassword = Hash::make('existing-super-admin-password');
        $legacyMatches = DB::table('users')
            ->where('email', $legacyEmail)
            ->orWhere('username', 'superadmin')
            ->get();
        $this->assertLessThanOrEqual(
            1,
            $legacyMatches->count(),
            'The legacy bootstrap email and username must not identify different user records.'
        );

        if ($legacyMatches->isNotEmpty()) {
            $legacySuperAdmin = $legacyMatches->first();
            $this->assertNull(
                $legacySuperAdmin->deleted_at ?? null,
                'A soft-deleted bootstrap identity must be explicitly reconciled before this test.'
            );
            $legacySuperAdminId = (int) $legacySuperAdmin->id;
            DB::table('users')->where('id', $legacySuperAdminId)->update([
                'username' => 'superadmin',
                'email' => $legacyEmail,
                'is_active' => false,
                'password' => $legacySuperAdminPassword,
                'updated_at' => now(),
            ]);
        } else {
            $legacySuperAdminId = DB::table('users')->insertGetId([
                'username' => 'superadmin',
                'email' => $legacyEmail,
                'first_name_am' => 'ሲስተም',
                'first_name_en' => 'System',
                'father_name_am' => 'አስተዳዳሪ',
                'father_name_en' => 'Administrator',
                'locale' => 'am',
                'is_active' => false,
                'password' => $legacySuperAdminPassword,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // The production default entry point must create the canonical legal entity itself.
        // Verify owner-controlled bootstrap mailboxes are honored on a fresh install.
        config()->set('app.bootstrap_admin_emails.super_admin', 'a5-super-admin@example.test');
        config()->set('app.bootstrap_admin_emails.platform_admin', 'a5-platform-admin@example.test');

        // Execute the exact Laravel default db:seed entry point.
        $defaultExitCode = Artisan::call('db:seed', ['--force' => true]);
        $this->assertSame(0, $defaultExitCode, Artisan::output());

        // The default entry point must seed the canonical identities and all
        // registered domain reference catalogues in the same invocation.
        $this->assertSame(1, DB::table('legal_entities')->where('code', 'MAALE-ARNA')->count());
        $this->assertSame('MAALE ARNA SC', DB::table('legal_entities')->where('code', 'MAALE-ARNA')->value('name_en'));
        $this->assertSame(1, DB::table('finance_entity_profiles')->where('profile_status', 'setup_required')->where('tax_profile_status', 'unconfigured')->where('approval_status', 'pending')->count());
        $this->assertSame(0, DB::table('journal_entries')->count(), 'First-install bootstrap must not create opening balances or journals.');
        $this->assertSame(0, DB::table('journal_lines')->count(), 'First-install bootstrap must not create journal lines.');
        $this->assertSame(102, DB::table('users')->count());
        $this->assertSame(1, DB::table('users')->where('email', 'a5-super-admin@example.test')->count());
        $reconciledSuperAdmin = DB::table('users')->where('username', 'superadmin')->first();
        $this->assertSame($legacySuperAdminId, (int) $reconciledSuperAdmin->id);
        $this->assertSame($legacySuperAdminPassword, $reconciledSuperAdmin->password);
        $this->assertSame(0, (int) $reconciledSuperAdmin->is_active, 'Mailbox rotation must not reactivate a disabled bootstrap account.');
        $this->assertSame(1, DB::table('users')->where('email', 'a5-platform-admin@example.test')->count());
        $this->assertSame(100, DB::table('shareholders')->count());
        $this->assertGreaterThan(0, DB::table('corporate_site_pages')->where('status', 'draft')->count());
        $this->assertSame(0, DB::table('corporate_site_pages')->where('status', 'published')->count());
        $this->assertSame(2, DB::table('share_classes')->count());
        $this->assertSame(0, DB::table('loan_products')->count());
        $this->assertSame(0, DB::table('versioned_policies')->where('policy_type', 'loan_product_rules')->count());
        $this->assertGreaterThan(0, DB::table('ledger_accounts')->count());

        // Re-run the core initializer independently to retain direct coverage
        // of its additive identity and draft-only corporate content behavior.
        $coreExitCode = Artisan::call('db:seed', ['--class' => ArnaCoreSeeder::class, '--force' => true]);
        $this->assertSame(0, $coreExitCode, Artisan::output());
        $this->assertSame(102, DB::table('users')->count(), 'Explicit initialization must create the configured two administrators and 100 shareholder user identities.');
        $this->assertSame(100, DB::table('shareholders')->count(), 'Explicit initialization must create the configured 100 shareholder profile/register rows.');
        $this->assertGreaterThan(0, DB::table('corporate_site_pages')->where('status', 'draft')->count(), 'Explicit initialization may insert source-grounded corporate pages as drafts.');
        $this->assertSame(0, DB::table('corporate_site_pages')->where('status', 'published')->count(), 'Initialization must never publish corporate content.');
        $this->assertGreaterThan(0, DB::table('tenants')->count());
        $this->assertGreaterThan(0, DB::table('platform_applications')->count());
        $this->assertGreaterThan(0, DB::table('permissions')->count());
        $this->assertGreaterThan(0, DB::table('roles')->count());
        $this->assertSame(2, DB::table('share_classes')->count());
        $this->assertGreaterThan(0, DB::table('ledger_accounts')->count());
        $this->assertSame(0, DB::table('loan_products')->count());
        $this->assertSame(0, DB::table('versioned_policies')->where('policy_type', 'loan_product_rules')->count());

        // Re-run the additive production initializer to prove idempotency
        // against the canonical user and shareholder source records.
        $exitCode = Artisan::call('db:seed', ['--class' => ArnaCoreSeeder::class, '--force' => true]);
        $this->assertSame(0, $exitCode, Artisan::output());

        $tenant = Tenant::query()->firstOrFail();

        // Re-run the broad platform role grant seeder after proxy permissions
        // exist. The super-admin wildcard must not silently acquire any
        // proxy identity, verification, review, approval, rejection or audit
        // authority; those require explicit role-spec entries.
        $superAdminRole = Role::query()->where('slug', 'super_admin')->firstOrFail();
        $this->runSeeder(RolePermissionSeeder::class);

        $tenantAccessSlugs = [
            'platform.access.assignments.read',
            'platform.access.assignments.manage',
            'platform.access.overrides.manage',
            'platform.access.audit.read',
        ];
        $tenantAccessPermissionIds = DB::table('permissions')
            ->whereIn('slug', $tenantAccessSlugs)
            ->pluck('id');
        $this->assertCount(4, $tenantAccessPermissionIds, 'The tenant-access API permissions must be part of the canonical permission catalogue.');

        foreach (['super_admin', 'platform_admin', 'tenant_admin'] as $roleSlug) {
            $role = Role::query()->where('slug', $roleSlug)->firstOrFail();
            $this->assertSame(
                4,
                DB::table('role_has_permissions')->where('role_id', $role->id)
                    ->whereIn('permission_id', $tenantAccessPermissionIds)->count(),
                "{$roleSlug} must receive the canonical tenant-access administration grants.",
            );
        }

        $proxyPermissionIds = DB::table('permissions')
            ->where('slug', 'like', 'governance.proxy.%')
            ->pluck('id');
        $this->assertCount(13, $proxyPermissionIds, 'The baseline must register the complete proxy permission catalogue, including own-record access.');

        $electionCommitteePermissionIds = DB::table('permissions')
            ->where('slug', 'like', 'governance.election.committee.%')
            ->pluck('id');
        $this->assertCount(7, $electionCommitteePermissionIds, 'The baseline must register the election committee permission definitions.');
        $this->assertSame(
            0,
            DB::table('role_has_permissions')->whereIn('permission_id', $electionCommitteePermissionIds)->count(),
            'Election committee permission definitions must not grant committee authority to any role.',
        );
        $this->assertSame(
            0,
            DB::table('role_has_permissions')
                ->where('role_id', $superAdminRole->id)
                ->whereIn('permission_id', $proxyPermissionIds)
                ->count(),
            'Proxy permissions must be excluded from broad wildcard role grants.',
        );

        // An Owner-managed, non-catalogue grant must survive the default baseline.
        $shareholderRole = Role::query()->where('slug', 'shareholder')->firstOrFail();
        $customPermissionId = DB::table('permissions')->insertGetId([
            'name_am' => 'የሙከራ ብጁ ፈቃድ',
            'name_en' => 'Owner-managed custom permission',
            'slug' => 'test.owner-managed.custom',
            'description_am' => 'የግል የሙከራ ፈቃድ',
            'description_en' => 'Owner-managed preservation fixture',
            'category' => 'test',
            'scope' => 'global',
            'tenant_id' => null,
            'application_id' => null,
            'is_active' => true,
            'is_system' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('role_has_permissions')->insert([
            'role_id' => $shareholderRole->id,
            'permission_id' => $customPermissionId,
            'assigned_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('legal_entities')->insert([
            'tenant_id' => $tenant->id,
            'code' => 'CI-LIFECYCLE-ENTITY',
            'name_am' => 'የሙከራ ሕጋዊ አካል',
            'name_en' => 'CI Lifecycle Test Entity',
            'base_currency' => 'ETB',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Verify the controlled Finance chart seeder independently and twice; loan catalogues remain disabled.
        $this->runSeeder(FinanceChartOfAccountsSeeder::class);
        $coaSnapshot = $this->tableSnapshot('ledger_accounts');
        $this->assertNotSame('', $coaSnapshot);
        $this->runSeeder(FinanceChartOfAccountsSeeder::class);
        $this->assertSame($coaSnapshot, $this->tableSnapshot('ledger_accounts'));

        // Loan products and financial terms are intentionally absent from the default production seed.
        $this->assertSame(0, DB::table('loan_products')->count());
        $this->assertSame(0, DB::table('versioned_policies')->where('policy_type', 'loan_product_rules')->count());



        $this->assertSame(102, DB::table('users')->count());
        $this->assertSame(100, DB::table('shareholders')->count());

        // Reference catalogues are allowed to be added by the first baseline
        // run. Existing identities, shareholder register, financial and other
        // operational records must remain byte-for-byte stable.
        $protectedBefore = $this->snapshotPersistentTables(excludeBaselineReferenceTables: true);
        $this->runDefaultSeeder();
        $this->assertTrue(
            DB::table('role_has_permissions')
                ->where('role_id', $shareholderRole->id)
                ->where('permission_id', $customPermissionId)
                ->exists(),
            'Complete default seeding must preserve Owner-managed role-permission grants.',
        );
        $protectedAfter = $this->snapshotPersistentTables(excludeBaselineReferenceTables: true);
        $this->assertSame($protectedBefore, $protectedAfter, 'A repeat complete initialization must preserve existing business records.');

        // A second default run must also preserve all reference records and
        // all composite RBAC grants without duplicates or detachment.
        $first = $this->snapshotPersistentTables();
        $this->runDefaultSeeder();
        $second = $this->snapshotPersistentTables();
        $this->assertSame($first, $second, 'A second complete default run must not delete, duplicate or mutate persistent data or grants.');
        $this->assertTrue(
            DB::table('role_has_permissions')
                ->where('role_id', $shareholderRole->id)
                ->where('permission_id', $customPermissionId)
                ->exists(),
            'Repeated baseline runs must preserve Owner-managed role-permission grants.',
        );
        $this->assertSame(102, DB::table('users')->count());
        $this->assertSame(100, DB::table('shareholders')->count());
    }

    private function runDefaultSeeder(): void
    {
        $output = $this->runSeeder(\Database\Seeders\DatabaseSeeder::class);
        $this->assertStringContainsString(
            'ARNA production initialization finished: approved core, share-class and Finance references executed; demo fixtures and retired loan catalogue/policy seeders excluded.',
            $output,
        );
    }

    private function runSeeder(string $seederClass): string
    {
        $exitCode = Artisan::call('db:seed', ['--class' => $seederClass, '--force' => true]);
        $output = Artisan::output();
        $this->assertSame(0, $exitCode, $output);

        return $output;
    }

    private function tableSnapshot(string $table): string
    {
        $rows = DB::table($table)->get()->map(
            static fn (object $row): string => json_encode($row, JSON_THROW_ON_ERROR)
        )->all();
        sort($rows, SORT_STRING);

        return hash('sha256', implode("\n", $rows));
    }

    /**
     * @return array<string, string>
     */
    private function snapshotPersistentTables(bool $excludeBaselineReferenceTables = false): array
    {
        $volatile = ['cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'sessions'];
        $baselineReferences = [
            'tenants',
            'platform_applications',
            'permissions',
            'roles',
            'role_has_permissions',
            'share_classes',
        ];
        $snapshot = [];

        foreach (Schema::getTableListing() as $table) {
            // MySQL may return schema-qualified names (database.table).
            // Normalize only for exclusion matching; retain the original
            // name for querying and snapshot keys.
            $unqualifiedTable = substr($table, (strrpos($table, '.') ?: -1) + 1);

            if (in_array($unqualifiedTable, $volatile, true)
                || ($excludeBaselineReferenceTables && in_array($unqualifiedTable, $baselineReferences, true))) {
                continue;
            }

            $snapshot[$table] = $this->tableSnapshot($table);
        }

        ksort($snapshot);

        return $snapshot;
    }
}
