<?php

declare(strict_types=1);

namespace Tests\Unit;

use Database\Seeders\Data\RoleCatalogue;
use Database\Seeders\Data\RolePermissionGrants;
use MaaleArna\Arna\Core\Domains\Finance\Database\Seeders\FinanceRoleCatalogue;
use MaaleArna\Arna\Core\Domains\Finance\Database\Seeders\FinancePermissionCatalogue;
use Database\Seeders\Data\PermissionCatalogue;
use Database\Seeders\RolePermissionSeeder;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Models\UserRoleAssignment;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class PolicyV2RoleGrantContractTest extends TestCase
{
    #[Test]
    public function the_policy_v2_role_catalogue_contains_the_required_operational_roles(): void
    {
        $roles = array_values(array_unique([
            ...array_keys(RoleCatalogue::ROWS),
            ...array_keys(FinanceRoleCatalogue::ROWS),
        ]));

        foreach (['super_admin', 'platform_admin', 'tenant_admin', 'manager', 'finance_manager', 'hr_manager', 'shareholder', 'board', 'president', 'secretary', 'cashier', 'ceo', 'coo', 'auditor', 'committee'] as $slug) {
            self::assertContains($slug, $roles);
            self::assertArrayHasKey($slug, RolePermissionGrants::MAP);
        }
    }

    #[Test]
    public function every_catalogued_role_receives_common_application_entry_without_implied_data_authority(): void
    {
        foreach (RolePermissionGrants::MAP as $role => $grants) {
            foreach (RolePermissionGrants::COMMON_APP_ENTRY as $permission) {
                self::assertContains($permission, $grants, "Missing common app entry {$permission} for {$role}");
            }
        }

        self::assertContains('app.admin.access', RolePermissionGrants::MAP['tenant_admin']);
        self::assertContains('app.admin.access', RolePermissionGrants::MAP['president']);
        foreach (['manager', 'finance_manager', 'hr_manager', 'shareholder', 'board', 'secretary', 'cashier', 'coo', 'auditor', 'committee'] as $role) {
            self::assertNotContains('app.admin.access', RolePermissionGrants::MAP[$role], "{$role} must not receive Administration entry by default");
        }
    }

    #[Test]
    public function core_application_entry_grants_match_the_canonical_matrix(): void
    {
        $expected = [
            'platform_admin' => ['app.admin.access', 'app.calendar.access'],
            'tenant_admin' => ['app.admin.access', 'app.arna.access', 'app.calendar.access', 'app.finance.access', 'app.hr.access', 'app.portal.access'],
            'manager' => ['app.calendar.access', 'app.finance.access', 'app.hr.access', 'app.portal.access'],
            'finance_manager' => ['app.finance.access'],
            'hr_manager' => ['app.hr.access'],
            'shareholder' => ['app.calendar.access', 'app.portal.access'],
            'board' => ['app.calendar.access', 'app.finance.access', 'app.portal.access'],
            'president' => ['app.admin.access', 'app.arna.access', 'app.calendar.access', 'app.finance.access', 'app.hr.access', 'app.portal.access'],
            'secretary' => ['app.calendar.access', 'app.portal.access'],
            'cashier' => ['app.finance.access'],
            'ceo' => ['app.admin.access', 'app.arna.access', 'app.calendar.access', 'app.finance.access', 'app.hr.access', 'app.portal.access'],
            'coo' => [],
            'auditor' => [],
            'committee' => [],
        ];
        $appPermissions = [
            'app.portal.access', 'app.calendar.access', 'app.finance.access',
            'app.admin.access', 'app.hr.access', 'app.arna.access',
        ];

        foreach (['shareholder', 'board', 'cashier'] as $role) {
            foreach (['task.view', 'task.create', 'task.update'] as $permission) {
                self::assertNotContains($permission, RolePermissionGrants::MAP[$role], "{$role} must not inherit generic task access");
                self::assertContains($permission, RolePermissionSeeder::POLICY_V2_REVOKED_GRANTS[$role], "{$role} must have stale {$permission} revoked");
            }
        }

        self::assertContains('*', RolePermissionGrants::MAP['super_admin']);
        foreach ($expected as $role => $expectedPermissions) {
            $actual = array_values(array_intersect($appPermissions, RolePermissionGrants::MAP[$role]));
            sort($actual);
            sort($expectedPermissions);
            self::assertSame($expectedPermissions, $actual, "Application-entry mismatch for {$role}");
        }
    }

    #[Test]
    public function shareholder_governance_entry_is_limited_to_the_safe_overview_surface(): void
    {
        $reflection = new \ReflectionClass(\MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernanceRolesSeeder::class);
        $matrix = $reflection->getReflectionConstant('ROLE_PERMISSIONS')->getValue();

        self::assertContains('app.governance.access', $matrix['shareholder']);
        self::assertContains('governance.view', $matrix['shareholder']);
        self::assertContains('governance.body.view', $matrix['shareholder']);
        foreach (['governance.meeting.view', 'governance.member.view', 'governance.proxy.view', 'governance.election.view'] as $permission) {
            self::assertNotContains($permission, $matrix['shareholder']);
        }

        foreach (['super_admin', 'platform_admin', 'tenant_admin', 'manager', 'shareholder', 'board', 'president', 'secretary', 'ceo'] as $role) {
            self::assertContains('app.governance.access', $matrix[$role], "{$role} is granted Governance entry by the canonical matrix");
        }
        foreach (['finance_manager', 'hr_manager', 'cashier', 'coo', 'auditor', 'committee'] as $role) {
            self::assertSame([], $matrix[$role], "{$role} must not receive Governance entry by default");
        }
    }

    #[Test]
    public function manager_shareholder_board_and_hr_manager_do_not_receive_generic_file_enumeration(): void
    {
        foreach (['manager', 'shareholder', 'board', 'hr_manager', 'president', 'secretary', 'finance_manager', 'cashier'] as $role) {
            foreach (['file.list', 'file.view', 'file.download'] as $permission) {
                self::assertNotContains($permission, RolePermissionGrants::MAP[$role], "{$role} must not receive {$permission}");
            }
        }

        self::assertNotContains('task.view_all', RolePermissionGrants::MAP['manager']);
        self::assertContains('app.hr.access', RolePermissionGrants::MAP['manager']);
        self::assertNotContains('file.share', RolePermissionGrants::MAP['tenant_admin']);
        self::assertNotContains('user.list', RolePermissionGrants::MAP['manager']);
    }

    #[Test]
    public function every_common_application_entry_permission_exists_in_a_seeded_catalogue(): void
    {
        $slugs = array_merge(
            array_column(PermissionCatalogue::ROWS, 'slug'),
            array_column(FinancePermissionCatalogue::ROWS, 'slug'),
        );

        foreach (RolePermissionGrants::COMMON_APP_ENTRY as $permission) {
            self::assertContains($permission, $slugs, "Missing permission catalogue row: {$permission}");
        }
    }

    #[Test]
    public function launcher_api_uses_central_authorization_and_returns_readiness_separately(): void
    {
        $controller = file_get_contents(base_path('app/Http/Controllers/ApplicationController.php'));

        self::assertIsString($controller);
        self::assertStringContainsString('getAccessibleApplications($user)', $controller);
        self::assertStringContainsString("'is_frontend_ready' => \$application->is_frontend_ready", $controller);
        self::assertStringNotContainsString('->filter(static fn (PlatformApplication $application): bool => (bool) $application->is_frontend_ready)', $controller);
    }

    #[Test]
    public function role_grant_reconciliation_dispatches_cache_invalidation_after_additions_and_revocations(): void
    {
        $seeder = file_get_contents(base_path('database/seeders/RolePermissionSeeder.php'));

        self::assertIsString($seeder);
        self::assertStringContainsString('RolePermissionsChanged::dispatch(', $seeder);
        self::assertStringContainsString('syncWithoutDetaching($permissionIds)', $seeder);
        self::assertStringContainsString('permissions()->detach(', $seeder);
    }

    #[Test]
    public function governance_role_reconciliation_invalidates_permission_caches(): void
    {
        $seeder = file_get_contents(base_path('arna_core/src/Domains/Governance/Database/Seeders/GovernanceRolesSeeder.php'));

        self::assertIsString($seeder);
        self::assertStringContainsString('RolePermissionsChanged::dispatch(', $seeder);
        self::assertStringContainsString('$role->permissions()->sync($composite)', $seeder);
    }

    #[Test]
    public function the_reconciler_revokes_policy_v2_prohibited_legacy_grants(): void
    {
        self::assertContains('file.view', RolePermissionSeeder::POLICY_V2_REVOKED_GRANTS['manager']);
        self::assertNotContains('app.admin.access', RolePermissionSeeder::POLICY_V2_REVOKED_GRANTS['president']);
        self::assertNotContains('app.admin.access', RolePermissionSeeder::POLICY_V2_REVOKED_GRANTS['tenant_admin']);
        self::assertNotContains('app.hr.access', RolePermissionSeeder::POLICY_V2_REVOKED_GRANTS['manager']);
        self::assertContains('app.admin.access', RolePermissionSeeder::POLICY_V2_REVOKED_GRANTS['board']);
        self::assertContains('finance.journal.post', RolePermissionSeeder::POLICY_V2_REVOKED_GRANTS['cashier']);
        self::assertContains('role.list', RolePermissionSeeder::POLICY_V2_REVOKED_GRANTS['ceo']);
    }

    #[Test]
    public function auditor_and_committee_defaults_are_non_privileged_and_coo_has_entry_only_workspace_access(): void
    {
        self::assertSame(
            [...RolePermissionGrants::COMMON_APP_ENTRY, 'audit.view'],
            RolePermissionGrants::MAP['auditor'],
        );
        self::assertSame(RolePermissionGrants::COMMON_APP_ENTRY, RolePermissionGrants::MAP['committee']);
        self::assertSame([...RolePermissionGrants::COMMON_APP_ENTRY, 'organization.management.access'], RolePermissionGrants::MAP['coo']);
    }

    #[Test]
    public function cashier_does_not_inherit_journal_posting_or_financial_reporting(): void
    {
        self::assertNotContains('finance.journal.post', RolePermissionGrants::MAP['cashier']);
        self::assertNotContains('finance.report.view', RolePermissionGrants::MAP['cashier']);
        self::assertContains('finance.governance_settlement.execute', RolePermissionGrants::MAP['cashier']);
    }
    #[Test]
    public function a_manager_role_requires_a_department_assignment_not_a_tenant_wide_assignment(): void
    {
        $role = new Role();
        $role->slug = 'manager';
        $role->scope = 'tenant';

        $tenantWide = new UserRoleAssignment([
            'tenant_id' => 17,
            'scope_type' => 'tenant',
            'status' => 'active',
        ]);
        $tenantWide->setRelation('role', $role);
        self::assertFalse($tenantWide->isEffective());

        $departmentScoped = new UserRoleAssignment([
            'tenant_id' => 17,
            'department_id' => 4,
            'scope_type' => 'department',
            'status' => 'active',
        ]);
        $departmentScoped->setRelation('role', $role);
        self::assertTrue($departmentScoped->isEffective());
    }

    #[Test]
    public function finance_hr_and_committee_roles_require_their_specific_scope_bindings(): void
    {
        $financeRole = new Role();
        $financeRole->slug = 'finance_manager';
        $financeRole->scope = 'application';
        $finance = new UserRoleAssignment([
            'tenant_id' => 17,
            'application_id' => 3,
            'financial_entity_id' => 8,
            'scope_type' => 'financial_entity',
            'status' => 'active',
        ]);
        $finance->setRelation('role', $financeRole);
        self::assertTrue($finance->isEffective());

        $hrRole = new Role();
        $hrRole->slug = 'hr_manager';
        $hrRole->scope = 'application';
        $hr = new UserRoleAssignment([
            'tenant_id' => 17,
            'application_id' => 4,
            'hr_unit_id' => 6,
            'scope_type' => 'hr_unit',
            'status' => 'active',
        ]);
        $hr->setRelation('role', $hrRole);
        self::assertTrue($hr->isEffective());

        $committeeRole = new Role();
        $committeeRole->slug = 'committee';
        $committeeRole->scope = 'tenant';
        $committee = new UserRoleAssignment([
            'tenant_id' => 17,
            'committee_id' => 9,
            'scope_type' => 'committee',
            'status' => 'active',
        ]);
        $committee->setRelation('role', $committeeRole);
        self::assertFalse($committee->isEffective());

        $committee->mandate = ['authority' => 'election-review', 'starts_at' => '2020-01-01', 'ends_at' => '2021-01-01'];
        self::assertFalse($committee->isEffective());

        $committee->mandate = ['authority' => 'election-review', 'starts_at' => '2027-01-01', 'ends_at' => '2027-12-31'];
        self::assertFalse($committee->isEffective());

        $committee->mandate = ['authority' => 'election-review', 'starts_at' => '2026-01-01', 'ends_at' => '2026-12-31'];
        self::assertTrue($committee->isEffective());
    }

    #[Test]
    public function platform_admin_keeps_common_app_entry_but_privileged_permissions_are_application_scoped(): void
    {
        $service = file_get_contents(base_path('arna_core/src/Authorization/Services/AuthorizationService.php'));

        self::assertIsString($service);
        self::assertStringContainsString('$isCommonEntry = $permissionCheck && in_array($permissionSlug, $commonEntryPermissions, true);', $service);
        $commonStart = strpos($service, '$commonEntryPermissions = [');
        $commonEnd = strpos($service, '];', $commonStart);
        self::assertNotFalse($commonStart);
        self::assertNotFalse($commonEnd);
        $common = substr($service, $commonStart, $commonEnd - $commonStart);
        foreach (['app.app.access', 'app.launcher.access', 'notifications.view', 'announcement.view', 'user.profile.view'] as $permission) {
            self::assertStringContainsString("'{$permission}'", $common);
        }
        foreach (['app.portal.access', 'app.finance.access', 'app.arna.access', 'app.admin.access', 'app.calendar.access', 'app.governance.access'] as $permission) {
            self::assertStringNotContainsString("'{$permission}'", $common, "{$permission} must remain application-scoped");
        }
        self::assertStringContainsString("where('ura.application_id', \$platformApplicationId)", $service);
        self::assertStringContainsString('if ($isCommonEntry)', $service);
        self::assertStringContainsString("where('ura.mandate->authority', '!=', '')", $service);
        self::assertStringNotContainsString("'dashboard.executive.view',", $service);
    }

    #[Test]
    public function platform_admin_requires_an_explicit_application_assignment(): void
    {
        $role = new Role();
        $role->slug = 'platform_admin';
        $role->scope = 'platform';

        $unscoped = new UserRoleAssignment([
            'scope_type' => 'application',
            'status' => 'active',
        ]);
        $unscoped->setRelation('role', $role);
        self::assertFalse($unscoped->isEffective());

        $scoped = new UserRoleAssignment([
            'application_id' => 5,
            'scope_type' => 'application',
            'status' => 'active',
        ]);
        $scoped->setRelation('role', $role);
        self::assertTrue($scoped->isEffective());
    }

}
