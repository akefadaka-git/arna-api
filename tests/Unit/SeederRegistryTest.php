<?php

declare(strict_types=1);

namespace Tests\Unit;

use Database\Seeders\ArnaCoreSeeder;
use Database\Seeders\ArnaBaselineSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\Support\SeederRegistry;
use InvalidArgumentException;
use MaaleArna\Arna\Core\Domains\Loan\Database\Seeders\LoanProductRulesPolicySeeder;
use MaaleArna\Arna\Core\Domains\Loan\Database\Seeders\LoanProductsSeeder;
use MaaleArna\Arna\Core\Domains\Finance\Database\Seeders\FinanceChartOfAccountsSeeder;
use MaaleArna\Arna\Core\Domains\Shareholder\Database\Seeders\ShareClassSeeder;
use RuntimeException;
use Tests\TestCase;

final class SeederRegistryTest extends TestCase
{
    public function test_registry_covers_all_thirty_runnable_seeders(): void
    {
        $definitions = SeederRegistry::definitions();

        $this->assertCount(30, $definitions);
        $this->assertArrayHasKey(DatabaseSeeder::class, $definitions);
        $this->assertArrayHasKey(ArnaBaselineSeeder::class, $definitions);
        $this->assertArrayHasKey(ArnaCoreSeeder::class, $definitions);
        $this->assertArrayHasKey(\Database\Seeders\DomainCatalogueSeeder::class, $definitions);
        $this->assertArrayHasKey(\Database\Seeders\LegalEntityBootstrapSeeder::class, $definitions);

        SeederRegistry::validate();
        $this->assertCount(30, SeederRegistry::executionOrder());
    }

    public function test_every_registered_seeder_has_the_required_audit_metadata(): void
    {
        foreach (SeederRegistry::definitions() as $class => $definition) {
            $this->assertNotSame('', $definition['owner_domain'], $class);
            $this->assertNotSame('', $definition['purpose'], $class);
            $this->assertArrayHasKey('tables_written', $definition, $class);
            $this->assertArrayHasKey('required_migrations', $definition, $class);
            $this->assertArrayHasKey('prerequisites', $definition, $class);
            if ($definition['tables_written'] !== []) {
                $this->assertNotEmpty($definition['required_migrations'], $class . ' must declare its schema migrations.');
            }
            $this->assertArrayHasKey('natural_keys', $definition, $class);
            $this->assertArrayHasKey('write_semantics', $definition, $class);
            $this->assertArrayHasKey('operator_data_overwrite_risk', $definition, $class);
            $this->assertArrayHasKey('idempotency', $definition, $class);
            $this->assertArrayHasKey('approval_requirements', $definition, $class);
            $this->assertArrayHasKey('environment_eligibility', $definition, $class);
        }
    }


    public function test_every_declared_migration_path_exists(): void
    {
        foreach (SeederRegistry::definitions() as $class => $definition) {
            foreach ($definition['required_migrations'] as $migration) {
                $this->assertFileExists(base_path($migration), "{$class} references missing migration {$migration}.");
            }
        }
    }

    public function test_execution_order_places_every_prerequisite_before_its_dependent(): void
    {
        $order = SeederRegistry::executionOrder();
        $positions = array_flip($order);

        foreach (SeederRegistry::definitions() as $class => $definition) {
            foreach ($definition['prerequisites'] as $dependency) {
                $this->assertLessThan(
                    $positions[$class],
                    $positions[$dependency],
                    "{$dependency} must execute before {$class}."
                );
            }
        }
    }

    public function test_default_baseline_execution_order_is_dependency_first_and_excludes_fixtures(): void
    {
        $this->assertSame([
            \Database\Seeders\TenantSeeder::class,
            \Database\Seeders\ApplicationSeeder::class,
            \Database\Seeders\PermissionSeeder::class,
            \Database\Seeders\RoleSeeder::class,
            \Database\Seeders\RolePermissionSeeder::class,
            \MaaleArna\Arna\Core\Domains\Shareholder\Database\Seeders\ShareholderPermissionsSeeder::class,
            \MaaleArna\Arna\Core\Domains\Shareholder\Database\Seeders\ShareholderRolesSeeder::class,
            \MaaleArna\Arna\Core\Domains\Wallet\Database\Seeders\WalletPermissionsSeeder::class,
            \MaaleArna\Arna\Core\Domains\Wallet\Database\Seeders\WalletRolesSeeder::class,
            \MaaleArna\Arna\Core\Domains\Loan\Database\Seeders\LoanPermissionsSeeder::class,
            \MaaleArna\Arna\Core\Domains\Loan\Database\Seeders\LoanRolesSeeder::class,
            \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernanceApplicationSeeder::class,
            \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernancePermissionsSeeder::class,
            \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\ProxyPermissionsSeeder::class,
            \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\ProxyRolePermissionsSeeder::class,
            \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernanceElectionCommitteePermissionsSeeder::class,
            \MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernanceRolesSeeder::class,
        ], SeederRegistry::baselineExecutionOrder());

        $definitions = SeederRegistry::definitions();
        $this->assertSame('baseline', $definitions[\MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernanceElectionCommitteePermissionsSeeder::class]['execution_mode']);
        $this->assertSame('reference_only', $definitions[\MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernanceElectionCommitteePermissionsSeeder::class]['safety_classification']);
        $this->assertNotContains(ArnaCoreSeeder::class, SeederRegistry::baselineExecutionOrder());
        $this->assertNotContains(ShareClassSeeder::class, SeederRegistry::baselineExecutionOrder());
        $this->assertNotContains(LoanProductRulesPolicySeeder::class, SeederRegistry::baselineExecutionOrder());
    }

    public function test_default_database_seeder_registers_the_complete_initialization_graph(): void
    {
        $definition = SeederRegistry::definitions()[DatabaseSeeder::class];

        $this->assertSame('authoritative_initialization', $definition['execution_mode']);
        $this->assertSame('orchestrator_only', $definition['safety_classification']);
        $this->assertSame([
            ArnaCoreSeeder::class,
            ShareClassSeeder::class,
            FinanceChartOfAccountsSeeder::class,
        ], $definition['prerequisites']);
        $this->assertNotContains(LoanProductsSeeder::class, $definition['prerequisites']);
        $this->assertNotContains(LoanProductRulesPolicySeeder::class, $definition['prerequisites']);
        $this->assertSame([], $definition['tables_written']);
    }

    public function test_default_initialization_includes_identity_and_controlled_domain_seeders(): void
    {
        $definitions = SeederRegistry::definitions();

        $this->assertSame('authoritative_initialization', $definitions[ArnaCoreSeeder::class]['execution_mode']);
        $this->assertContains(\Database\Seeders\DomainCatalogueSeeder::class, $definitions[ArnaCoreSeeder::class]['prerequisites']);
        $this->assertArrayHasKey(\Database\Seeders\DomainCatalogueSeeder::class, $definitions);
        $this->assertSame('orchestrator_only', $definitions[ArnaCoreSeeder::class]['safety_classification']);
        $this->assertContains('production (explicit approval only)', $definitions[ArnaCoreSeeder::class]['environment_eligibility']);

        $this->assertSame('authoritative_records', $definitions[\Database\Seeders\AdminUserSeeder::class]['safety_classification']);
        $this->assertSame('authoritative_records', $definitions[\Database\Seeders\ShareholderSeeder::class]['safety_classification']);
        $this->assertContains('production (explicit approval only)', $definitions[\Database\Seeders\AdminUserSeeder::class]['environment_eligibility']);
        $this->assertContains('production (explicit approval only)', $definitions[\Database\Seeders\ShareholderSeeder::class]['environment_eligibility']);

        $this->assertSame('domain_reference', $definitions[ShareClassSeeder::class]['execution_mode']);
        $this->assertSame('controlled_reference', $definitions[ShareClassSeeder::class]['safety_classification']);
        $this->assertSame('domain_reference', $definitions[LoanProductsSeeder::class]['execution_mode']);
        $this->assertSame('controlled_reference', $definitions[LoanProductsSeeder::class]['safety_classification']);
        $this->assertSame([], $definitions[LoanProductsSeeder::class]['tables_written']);
        $this->assertSame([], $definitions[LoanProductsSeeder::class]['required_migrations']);

        $this->assertSame('domain_reference', $definitions[LoanProductRulesPolicySeeder::class]['execution_mode']);
        $this->assertSame('controlled_reference', $definitions[LoanProductRulesPolicySeeder::class]['safety_classification']);
        $this->assertSame([], $definitions[LoanProductRulesPolicySeeder::class]['tables_written']);
        $this->assertSame([], $definitions[LoanProductRulesPolicySeeder::class]['required_migrations']);

        $this->assertSame('authoritative_initialization', $definitions[\Database\Seeders\CorporateSiteBaselineSeeder::class]['execution_mode']);
        $this->assertSame('reference_only', $definitions[\Database\Seeders\CorporateSiteBaselineSeeder::class]['safety_classification']);
    }

    public function test_validation_rejects_an_unregistered_prerequisite(): void
    {
        $definitions = SeederRegistry::definitions();
        $definitions[DatabaseSeeder::class]['prerequisites'][] = 'Tests\Fixtures\MissingSeeder';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('depends on unregistered seeder');
        SeederRegistry::validate($definitions);
    }

    public function test_validation_rejects_a_dependency_cycle(): void
    {
        $definitions = SeederRegistry::definitions();
        $definitions[ArnaBaselineSeeder::class]['prerequisites'][] = DatabaseSeeder::class;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('dependency cycle');
        SeederRegistry::validate($definitions);
    }
}
