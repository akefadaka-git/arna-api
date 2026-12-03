<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\ArnaCoreSeeder;
use Database\Seeders\TenantSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
    use RefreshDatabase;

    public function test_default_baseline_is_repeatable_and_preserves_existing_and_financial_records(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('This integration test requires the disposable MySQL clean-install database.');
        }

        // Build only the authoritative source-record prerequisite. The test
        // owns this fixture so it is independent of any earlier CI seed run.
        $tenantExitCode = Artisan::call('db:seed', [
            '--class' => TenantSeeder::class,
            '--force' => true,
        ]);
        $this->assertSame(0, $tenantExitCode, Artisan::output());
        $tenant = Tenant::query()->firstOrFail();
        DB::table('legal_entities')->insert([
            'tenant_id' => $tenant->id,
            'code' => 'CI-ARNA-BASELINE-ENTITY',
            'name_am' => 'የሙከራ ሕጋዊ አካል',
            'name_en' => 'CI ARNA Baseline Test Entity',
            'base_currency' => 'ETB',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Execute the exact Laravel default db:seed entry point first.
        $defaultExitCode = Artisan::call('db:seed', ['--force' => true]);
        $this->assertSame(0, $defaultExitCode, Artisan::output());

        // The default entry point is the safe reference baseline only.
        // It must not create bootstrap identities or shareholder register records.
        $this->assertSame(0, DB::table('users')->count(), 'Default baseline must not create administrator or shareholder identities.');
        $this->assertSame(0, DB::table('shareholders')->count(), 'Default baseline must not create shareholder register records.');

        // Identity provisioning remains a separate, explicit operation and is
        // exercised here only to retain coverage of its additive behavior.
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
        $this->assertSame(
            0,
            DB::table('share_classes')->count(),
            'Default baseline must not provision legal share classes before Articles and official-register reconciliation.',
        );
        $this->assertSame(0, DB::table('ledger_accounts')->count(), 'Default baseline must not provision the chart of accounts.');
        $this->assertSame(0, DB::table('loan_products')->count(), 'Default baseline must not provision loan products.');
        $this->assertSame(
            0,
            DB::table('versioned_policies')->where('policy_type', 'loan_product_rules')->count(),
            'Default baseline must not provision loan financial policies.',
        );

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
        $this->assertSame(3, DB::table('loan_products')->count());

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
            'Default baseline must preserve Owner-managed role-permission grants.',
        );
        $protectedAfter = $this->snapshotPersistentTables(excludeBaselineReferenceTables: true);
        $this->assertSame($protectedBefore, $protectedAfter, 'The first safe baseline run must preserve existing business records.');

        // A second default run must also preserve all reference records and
        // all composite RBAC grants without duplicates or detachment.
        $first = $this->snapshotPersistentTables();
        $this->runDefaultSeeder();
        $second = $this->snapshotPersistentTables();
        $this->assertSame($first, $second, 'A second safe baseline run must not delete, duplicate or mutate persistent data or grants.');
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
            'ARNA baseline complete: 16 registry-ordered reference seeders executed; identity and financial fixtures excluded.',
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
