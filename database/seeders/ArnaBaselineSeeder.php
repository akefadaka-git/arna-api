<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Database\Seeders\Support\SeederRegistry;
use MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernanceApplicationSeeder;
use MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernanceElectionCommitteePermissionsSeeder;
use MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernancePermissionsSeeder;
use MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernanceRolesSeeder;
use MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernanceSeeder;
use MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\ProxyPermissionsSeeder;
use MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\ProxyRolePermissionsSeeder;
use RuntimeException;
use MaaleArna\Arna\Core\Domains\Loan\Database\Seeders\LoanPermissionsSeeder;
use MaaleArna\Arna\Core\Domains\Loan\Database\Seeders\LoanRolesSeeder;
use MaaleArna\Arna\Core\Domains\Shareholder\Database\Seeders\ShareholderPermissionsSeeder;
use MaaleArna\Arna\Core\Domains\Shareholder\Database\Seeders\ShareholderRolesSeeder;
use MaaleArna\Arna\Core\Domains\Wallet\Database\Seeders\WalletPermissionsSeeder;
use MaaleArna\Arna\Core\Domains\Wallet\Database\Seeders\WalletRolesSeeder;

/**
 * Non-destructive reference-data baseline. Operational cohorts, identities,
 * credentials, legal/accounting setup and financial assumptions are separate.
 */
final class ArnaBaselineSeeder extends Seeder
{
    /** @var list<class-string> */
    private const EXPECTED_BASELINE_ORDER = [
        TenantSeeder::class,
        ApplicationSeeder::class,
        PermissionSeeder::class,
        RoleSeeder::class,
        RolePermissionSeeder::class,
        ShareholderPermissionsSeeder::class,
        ShareholderRolesSeeder::class,
        WalletPermissionsSeeder::class,
        WalletRolesSeeder::class,
        LoanPermissionsSeeder::class,
        LoanRolesSeeder::class,
        GovernanceApplicationSeeder::class,
        GovernancePermissionsSeeder::class,
        ProxyPermissionsSeeder::class,
        ProxyRolePermissionsSeeder::class,
        GovernanceElectionCommitteePermissionsSeeder::class,
        GovernanceRolesSeeder::class,
    ];

    public function run(): void
    {
        // Validate the complete registry and exact baseline order before the first write.
        $executionOrder = SeederRegistry::baselineExecutionOrder();
        if ($executionOrder !== self::EXPECTED_BASELINE_ORDER) {
            throw new RuntimeException(
                'ARNA baseline registry order does not match the reviewed orchestration plan. '
                . 'Reconcile the registry and orchestrator before running db:seed.'
            );
        }

        $tenant = app(TenantSeeder::class)->seed();
        $applications = app(ApplicationSeeder::class)->seed();
        $permissions = app(PermissionSeeder::class)->seed($applications);
        $roles = app(RoleSeeder::class)->seed($tenant, $applications);
        app(RolePermissionSeeder::class)->seed($roles, $permissions);

        $this->call([
            ShareholderPermissionsSeeder::class,
            ShareholderRolesSeeder::class,
            WalletPermissionsSeeder::class,
            WalletRolesSeeder::class,
            LoanPermissionsSeeder::class,
            LoanRolesSeeder::class,
            GovernanceSeeder::class,
        ]);

        $this->command?->info(sprintf(
            'ARNA baseline complete: %d registry-ordered reference seeders executed; identity and financial fixtures excluded.',
            count($executionOrder),
        ));
    }
}
