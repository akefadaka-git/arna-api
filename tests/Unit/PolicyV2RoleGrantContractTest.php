<?php

declare(strict_types=1);

namespace Tests\Unit;

use Database\Seeders\Data\RoleCatalogue;
use Database\Seeders\Data\RolePermissionGrants;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class PolicyV2RoleGrantContractTest extends TestCase
{
    #[Test]
    public function the_policy_v2_role_catalogue_contains_the_required_operational_roles(): void
    {
        $roles = array_keys(RoleCatalogue::ROWS);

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

        self::assertNotContains('app.admin.access', RolePermissionGrants::MAP['president']);
        self::assertNotContains('app.admin.access', RolePermissionGrants::MAP['board']);
        self::assertNotContains('app.admin.access', RolePermissionGrants::MAP['coo']);
        self::assertNotContains('app.admin.access', RolePermissionGrants::MAP['auditor']);
        self::assertNotContains('app.admin.access', RolePermissionGrants::MAP['committee']);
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
        self::assertNotContains('user.list', RolePermissionGrants::MAP['manager']);
    }

    #[Test]
    public function auditor_and_committee_defaults_are_non_privileged_until_scoped_assignments_exist(): void
    {
        self::assertSame(
            [...RolePermissionGrants::COMMON_APP_ENTRY, 'audit.view'],
            RolePermissionGrants::MAP['auditor'],
        );
        self::assertSame(RolePermissionGrants::COMMON_APP_ENTRY, RolePermissionGrants::MAP['committee']);
        self::assertSame(RolePermissionGrants::COMMON_APP_ENTRY, RolePermissionGrants::MAP['coo']);
    }

    #[Test]
    public function cashier_does_not_inherit_journal_posting_or_financial_reporting(): void
    {
        self::assertNotContains('finance.journal.post', RolePermissionGrants::MAP['cashier']);
        self::assertNotContains('finance.report.view', RolePermissionGrants::MAP['cashier']);
        self::assertContains('finance.governance_settlement.execute', RolePermissionGrants::MAP['cashier']);
    }
}
