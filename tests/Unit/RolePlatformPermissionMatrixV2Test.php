<?php

declare(strict_types=1);

namespace Tests\Unit;

use Database\Seeders\Data\RoleCatalogue;
use Database\Seeders\Data\RolePermissionGrants;
use MaaleArna\Arna\Core\Domains\Finance\Database\Seeders\FinancePermissionCatalogue;
use MaaleArna\Arna\Core\Domains\Finance\Database\Seeders\FinanceRolePermissionGrants;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class RolePlatformPermissionMatrixV2Test extends TestCase
{
    #[Test]
    public function platform_matrix_management_is_delegated_without_self_approval(): void
    {
        $platformAdmin = RolePermissionGrants::MAP['platform_admin'];
        self::assertContains('platform.authorization.matrix.view', $platformAdmin);
        self::assertContains('platform.authorization.matrix.manage', $platformAdmin);
        self::assertNotContains('platform.authorization.matrix.approve', $platformAdmin);

        $permissionSlugs = array_column(\Database\Seeders\Data\PermissionCatalogue::ROWS, 'slug');
        foreach ([
            'platform.authorization.matrix.view',
            'platform.authorization.matrix.manage',
            'platform.authorization.matrix.approve',
        ] as $slug) {
            self::assertContains($slug, $permissionSlugs);
        }

        foreach (['cfo', 'committee_chair', 'auditor', 'president', 'ceo'] as $role) {
            self::assertNotEmpty(RolePermissionGrants::REVOKED_GRANTS[$role] ?? [], $role);
        }
    }

    #[Test]
    public function administrator_catalogue_discovery_does_not_grant_application_entry(): void
    {
        $permissionSlugs = array_column(\\Database\\Seeders\\Data\\PermissionCatalogue::ROWS, 'slug');
        self::assertContains('platform.catalogue.discover', $permissionSlugs);
        self::assertContains('platform.catalogue.discover', RolePermissionGrants::MAP['platform_admin']);
        self::assertContains('platform.catalogue.discover', RolePermissionGrants::MAP['tenant_admin']);
        self::assertContains('platform.catalogue.discover', RolePermissionGrants::SCOPE_WILDCARD_EXCLUSIONS);

        foreach (['platform_admin', 'tenant_admin'] as $role) {
            self::assertContains('app.governance.access', RolePermissionGrants::MAP[$role]);
        }

        foreach (['app.finance.access', 'app.hr.access', 'app.portal.access', 'app.arna.access'] as $permission) {
            self::assertNotContains($permission, RolePermissionGrants::MAP['platform_admin']);
        }
    }

    #[Test]
    public function launcher_catalogue_uses_active_tenant_role_and_permission_scope(): void
    {
        $source = file_get_contents(base_path('app/Http/Controllers/ApplicationController.php'));
        self::assertIsString($source);
        foreach ([
            'TenantContextService::class',
            "where('roles.tenant_id'",
            "where('permissions.tenant_id'",
            "where('roles.is_active', true)",
            "where('permissions.is_active', true)",
            'hasEffectivePermission',
            "'can_access'",
        ] as $contract) {
            self::assertStringContainsString($contract, $source, $contract);
        }
    }

    #[Test]
    public function canonical_role_catalogue_contains_the_approved_profiles(): void
    {
        foreach ([
            'super_admin', 'platform_admin', 'tenant_admin', 'manager', 'cfo',
            'hr_manager', 'shareholder', 'board', 'president', 'secretary',
            'cashier', 'ceo', 'coo', 'auditor', 'committee', 'employee',
            'department_head', 'committee_chair',
        ] as $role) {
            self::assertArrayHasKey($role, RoleCatalogue::ROWS, $role);
        }
        self::assertArrayHasKey('finance_manager', RoleCatalogue::ROWS, 'legacy CFO alias remains available');
    }

    #[Test]
    public function personal_finance_capabilities_are_registered_and_granted_only_to_own_record_roles(): void
    {
        $personal = [
            'finance.personal.dashboard.view',
            'finance.personal.transaction.view_own',
            'finance.personal.transaction.create_own',
            'finance.personal.transaction.update_own',
            'finance.personal.transaction.submit_own',
            'finance.personal.wallet.view_own',
            'finance.personal.statement.view_own',
            'finance.personal.receipt.view_own',
        ];
        $catalogue = array_column(FinancePermissionCatalogue::ROWS, 'slug');
        foreach ($personal as $permission) {
            self::assertContains($permission, $catalogue, $permission);
        }

        $corporate = [
            'finance.entity.view', 'finance.entity.manage',
            'finance.account.view', 'finance.account.manage',
            'finance.period.view', 'finance.period.manage',
            'finance.journal.view', 'finance.journal.create',
            'finance.journal.post', 'finance.journal.reverse',
            'finance.report.view', 'finance.governance_settlement.configure',
            'finance.governance_settlement.approve', 'finance.governance_settlement.execute',
        ];

        foreach (['shareholder', 'committee', 'board', 'employee'] as $role) {
            $grants = FinanceRolePermissionGrants::MAP[$role];
            self::assertContains('app.finance.access', $grants, $role);
            foreach ($personal as $permission) {
                self::assertContains($permission, $grants, $role . ':' . $permission);
            }
            foreach ($corporate as $permission) {
                self::assertNotContains($permission, $grants, $role . ':' . $permission);
            }
        }
    }

    #[Test]
    public function role_grant_map_contains_each_new_profile_without_promoting_scoped_assignments(): void
    {
        foreach (['cfo', 'coo', 'auditor', 'committee', 'employee', 'department_head', 'committee_chair'] as $role) {
            self::assertArrayHasKey($role, RolePermissionGrants::MAP, $role);
        }
        self::assertArrayNotHasKey('department_coordinator', RoleCatalogue::ROWS);
        self::assertArrayNotHasKey('project_manager', RoleCatalogue::ROWS);
        self::assertArrayNotHasKey('project_coordinator', RoleCatalogue::ROWS);
        self::assertNotContains('app.governance.access', RolePermissionGrants::MAP['committee']);
        self::assertNotContains('app.governance.access', RolePermissionGrants::MAP['committee_chair']);
        self::assertNotContains('dashboard.executive.view', RolePermissionGrants::MAP['cfo']);
        self::assertNotContains('dashboard.executive.view', RolePermissionGrants::MAP['coo']);
        self::assertNotContains('audit.view', RolePermissionGrants::MAP['auditor']);
        self::assertContains('app.governance.access', RolePermissionGrants::REVOKED_GRANTS['committee_chair']);
        self::assertContains('dashboard.executive.view', RolePermissionGrants::REVOKED_GRANTS['cfo']);
        self::assertContains('audit.view', RolePermissionGrants::REVOKED_GRANTS['auditor']);
        foreach (array_column(FinancePermissionCatalogue::ROWS, 'slug') as $financePermission) {
            self::assertContains($financePermission, RolePermissionGrants::SCOPE_WILDCARD_EXCLUSIONS, $financePermission);
        }
        foreach (['shareholder', 'committee', 'board', 'employee'] as $role) {
            self::assertContains('app.finance.access', RolePermissionGrants::MAP[$role]);
        }
    }
}
