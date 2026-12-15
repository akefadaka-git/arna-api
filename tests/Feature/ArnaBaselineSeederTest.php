<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\ArnaCoreSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MaaleArna\Arna\Core\Domains\Finance\Database\Seeders\FinanceChartOfAccountsSeeder;
use MaaleArna\Arna\Core\Domains\Loan\Database\Seeders\LoanProductRulesPolicySeeder;
use MaaleArna\Arna\Core\Domains\Loan\Database\Seeders\LoanProductsSeeder;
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

        // This integration test can run after other MySQL feature tests have
        // inserted independent loan products or policies. Capture the baseline
        // and assert that initialization adds its catalogue without overwriting
        // existing product or policy records.
        $existingNonCatalogueLoanProductCount = DB::table('loan_products')
            ->whereNotIn('code', LoanProductsSeeder::PRODUCT_CODES)
            ->count();
        $existingLoanRulesPolicyCount = DB::table('versioned_policies')
            ->where('policy_type', 'loan_product_rules')
            ->count();
        $hasActiveLoanRulesPolicy = DB::table('versioned_policies')
            ->where('policy_type', 'loan_product_rules')
            ->whereNull('effective_until')
            ->where('effective_from', '<=', now())
            ->exists();
        $expectedLoanRulesPolicyCount = $existingLoanRulesPolicyCount
            + ($hasActiveLoanRulesPolicy ? 0 : 1);

        // The production default entry point must create the canonical legal entity itself.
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
        $this->assertSame(100, DB::table('shareholders')->count());
        $this->assertGreaterThan(0, DB::table('corporate_site_pages')->where('status', 'draft')->count());
        $this->assertSame(0, DB::table('corporate_site_pages')->where('status', 'published')->count());
        $this->assertSame(2, DB::table('share_classes')->count());
        $expectedLoanProductCount = $existingNonCatalogueLoanProductCount
            + (Tenant::query()->count() * count(LoanProductsSeeder::PRODUCT_CODES));
        $this->assertSame($expectedLoanProductCount, DB::table('loan_products')->count());
        $this->assertSame($expectedLoanRulesPolicyCount, DB::table('versioned_policies')->where('policy_type', 'loan_product_rules')->count());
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
        $this->assertSame($expectedLoanProductCount, DB::table('loan_products')->count());
        $this->assertSame($expectedLoanRulesPolicyCount, DB::table('versioned_policies')->where('policy_type', 'loan_product_rules')->count());

        // Re-run the additive production initializer to prove idempotency
        // against the canonical user and shareholder source records.
        $exitCode = Artisan::call('db:seed', ['--class' => ArnaCoreSeeder::class, '--force' => true]);
        $this->assertSame(0, $exitCode, Artisan::output());

        $tenant = Tenant::query()->firstOrFail();

        // Seed a stale Core permission to prove the Core role matrix is
        // authoritative, while non-Core domain permissions remain owned
        // by their respective composite-sync seeders.
        $shareholderRole = Role::query()->where('slug', 'shareholder')->firstOrFail();
        $fileUploadPermissionId = DB::table('permissions')->where('slug', 'file.upload')->value('id');
        $this->assertNotNull($fileUploadPermissionId);
        DB::table('role_has_permissions')->insertOrIgnore([
            'role_id' => $shareholderRole->id,
            'permission_id' => $fileUploadPermissionId,
            'assigned_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Re-run the broad platform role grant seeder after proxy permissions
        // exist. The super-admin wildcard must not silently acquire any
        // proxy identity, verification, review, approval, rejection or audit
        // authority; those require explicit role-spec entries.
        $superAdminRole = Role::query()->where('slug', 'super_admin')->firstOrFail();
        $this->runSeeder(RolePermissionSeeder::class);

        $roleGrants = static fn (string $roleSlug): array => DB::table('role_has_permissions')
            ->join('roles', 'roles.id', '=', 'role_has_permissions.role_id')
            ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->where('roles.slug', $roleSlug)
            ->pluck('permissions.slug')
            ->all();

        foreach (['president', 'ceo', 'tenant_admin'] as $roleSlug) {
            $grants = $roleGrants($roleSlug);
            foreach ([
                'app.app.access',
                'app.launcher.access',
                'app.portal.access',
                'app.calendar.access',
                'app.governance.access',
                'app.finance.access',
                'app.admin.access',
                'app.hr.access',
                'app.arna.access',
            ] as $applicationPermission) {
                $this->assertContains($applicationPermission, $grants, "{$roleSlug} must retain {$applicationPermission}.");
            }
        }

        $boardGrants = $roleGrants('board');
        foreach ([
            'app.app.access',
            'app.launcher.access',
            'app.portal.access',
            'app.calendar.access',
            'app.governance.access',
            'app.finance.access',
        ] as $applicationPermission) {
            $this->assertContains($applicationPermission, $boardGrants, "Board must retain {$applicationPermission}.");
        }
        foreach (['app.admin.access', 'app.hr.access', 'app.arna.access'] as $restrictedPermission) {
            $this->assertNotContains($restrictedPermission, $boardGrants, "Board must not receive {$restrictedPermission}.");
        }

        foreach (['file.list', 'file.view', 'file.download'] as $tenantWideFilePermission) {
            $this->assertNotContains($tenantWideFilePermission, $boardGrants, 'Board must not enumerate or read arbitrary tenant files.');
        }
        foreach (['documents.view', 'documents.review', 'documents.approve', 'documents.sign'] as $documentPermission) {
            $this->assertContains($documentPermission, $boardGrants, 'Board retains its explicitly governed document workflow permissions.');
        }

        $financeManagerGrants = $roleGrants('finance_manager');
        $this->assertContains('app.finance.access', $financeManagerGrants);
        $this->assertContains('finance.journal.post', $financeManagerGrants);
        $this->assertContains('finance.report.view', $financeManagerGrants);

        $cashierGrants = $roleGrants('cashier');
        $this->assertContains('app.finance.access', $cashierGrants);
        $this->assertContains('finance.governance_settlement.execute', $cashierGrants);
        $this->assertNotContains('finance.journal.post', $cashierGrants);
        $this->assertNotContains('finance.report.view', $cashierGrants);

        $shareholderGrants = $roleGrants('shareholder');
        $this->assertContains('app.portal.access', $shareholderGrants);
        $this->assertContains('app.governance.access', $shareholderGrants);
        $this->assertNotContains('app.finance.access', $shareholderGrants);
        $this->assertNotContains('app.admin.access', $shareholderGrants);
        $this->assertNotContains('app.hr.access', $shareholderGrants);
        $this->assertNotContains('app.arna.access', $shareholderGrants);
        foreach (['file.list', 'file.view', 'file.download'] as $tenantWideFilePermission) {
            $this->assertNotContains($tenantWideFilePermission, $shareholderGrants);
        }
        $this->assertSame(
            0,
            DB::table('role_has_permissions')
                ->where('role_id', $shareholderRole->id)
                ->where('permission_id', $fileUploadPermissionId)
                ->count(),
            'The Core role matrix must remove stale Core grants outside the shareholder specification.',
        );

        foreach ([
            'shareholder.view_own',
            'wallet.view_own',
            'wallet.statement.view_own',
            'loan.view_own',
            'loan.statement.view_own',
            'governance.body.view',
            'app.governance.access',
        ] as $domainPermissionSlug) {
            $permissionId = DB::table('permissions')->where('slug', $domainPermissionSlug)->value('id');
            $this->assertNotNull($permissionId, "Expected domain permission {$domainPermissionSlug} to be seeded.");
            $this->assertSame(
                1,
                DB::table('role_has_permissions')
                    ->where('role_id', $shareholderRole->id)
                    ->where('permission_id', $permissionId)
                    ->count(),
                "The Core role seeder must preserve {$domainPermissionSlug}.",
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

        // Verify each controlled financial seeder independently and twice.
        $this->runSeeder(FinanceChartOfAccountsSeeder::class);
        $coaSnapshot = $this->tableSnapshot('ledger_accounts');
        $this->assertNotSame('', $coaSnapshot);
        $this->runSeeder(FinanceChartOfAccountsSeeder::class);
        $this->assertSame($coaSnapshot, $this->tableSnapshot('ledger_accounts'));

        $this->runSeeder(LoanProductsSeeder::class);
        $this->assertSame($expectedLoanProductCount, DB::table('loan_products')->count());

        // The first policy-seeder run intentionally attaches the active
        // policy version to products that do not yet have one. Capture the
        // stable product baseline only after that expected initialization.
        $this->runSeeder(LoanProductRulesPolicySeeder::class);
        $this->assertSame(0, DB::table('loan_products')->whereNull('product_rules_policy_version_id')->count());
        $productSnapshot = $this->tableSnapshot('loan_products');
        $policySnapshot = $this->tableSnapshot('versioned_policies');
        $this->assertSame(1, DB::table('versioned_policies')
            ->where('policy_type', 'loan_product_rules')->count());

        // Subsequent runs must be idempotent: neither seeder may mutate
        // already-created products or the existing policy version.
        $this->runSeeder(LoanProductsSeeder::class);
        $this->runSeeder(LoanProductRulesPolicySeeder::class);
        $this->assertSame($productSnapshot, $this->tableSnapshot('loan_products'));
        $this->assertSame($policySnapshot, $this->tableSnapshot('versioned_policies'));
        $this->assertSame(0, DB::table('loan_products')->whereNull('product_rules_policy_version_id')->count());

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
            'ARNA complete database initialization finished: all registered production seeders executed in dependency order; fixtures excluded.',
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
