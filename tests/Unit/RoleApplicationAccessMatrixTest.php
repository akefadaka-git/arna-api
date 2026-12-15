<?php

declare(strict_types=1);

namespace Tests\Unit;

use Database\Seeders\Data\RolePermissionGrants;
use MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernanceRolesSeeder;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class RoleApplicationAccessMatrixTest extends TestCase
{
    #[Test]
    public function every_operational_role_can_enter_the_workspace_and_launcher(): void
    {
        foreach ([
            'platform_admin',
            'tenant_admin',
            'manager',
            'finance_manager',
            'hr_manager',
            'shareholder',
            'board',
            'president',
            'super_admin',
            'secretary',
            'cashier',
            'ceo',
        ] as $role) {
            if ($role === 'super_admin') {
                self::assertSame(['*'], RolePermissionGrants::MAP[$role]);
                continue;
            }
            self::assertContains('app.app.access', RolePermissionGrants::MAP[$role], $role);
            self::assertContains('app.launcher.access', RolePermissionGrants::MAP[$role], $role);
        }
    }

    #[Test]
    public function every_registered_role_matches_the_frozen_application_entry_matrix(): void
    {
        $governance = (new \ReflectionClass(GovernanceRolesSeeder::class))->getConstant('ROLE_PERMISSIONS');
        $expected = [
            'platform_admin' => ['app.admin.access', 'app.app.access', 'app.launcher.access', 'app.calendar.access', 'app.governance.access'],
            'tenant_admin' => ['app.portal.access', 'app.calendar.access', 'app.finance.access', 'app.hr.access', 'app.admin.access', 'app.arna.access', 'app.app.access', 'app.launcher.access', 'app.governance.access'],
            'manager' => ['app.app.access', 'app.launcher.access', 'app.calendar.access', 'app.finance.access', 'app.hr.access', 'app.portal.access', 'app.governance.access'],
            'finance_manager' => ['app.app.access', 'app.launcher.access', 'app.finance.access'],
            'hr_manager' => ['app.app.access', 'app.launcher.access', 'app.hr.access'],
            'shareholder' => ['app.app.access', 'app.launcher.access', 'app.calendar.access', 'app.portal.access', 'app.governance.access'],
            'board' => ['app.app.access', 'app.launcher.access', 'app.calendar.access', 'app.portal.access', 'app.finance.access', 'app.governance.access'],
            'president' => ['app.app.access', 'app.launcher.access', 'app.hr.access', 'app.arna.access', 'app.calendar.access', 'app.portal.access', 'app.finance.access', 'app.admin.access', 'app.governance.access'],
            'secretary' => ['app.app.access', 'app.launcher.access', 'app.calendar.access', 'app.portal.access', 'app.governance.access'],
            'cashier' => ['app.app.access', 'app.launcher.access', 'app.finance.access'],
            'ceo' => ['app.app.access', 'app.launcher.access', 'app.arna.access', 'app.calendar.access', 'app.portal.access', 'app.finance.access', 'app.hr.access', 'app.admin.access', 'app.governance.access'],
        ];

        foreach ($expected as $role => $expectedPermissions) {
            $grants = array_merge(
                RolePermissionGrants::MAP[$role],
                $governance[$role] ?? [],
            );
            $actual = array_values(array_unique(array_filter(
                $grants,
                static fn (string $permission): bool => str_starts_with($permission, 'app.')
                    && str_ends_with($permission, '.access'),
            )));
            sort($actual);
            sort($expectedPermissions);
            self::assertSame($expectedPermissions, $actual, $role);
        }

        self::assertSame(['*'], RolePermissionGrants::MAP['super_admin']);
    }

    #[Test]
    public function board_and_board_president_receive_only_their_approved_cross_application_entry_without_super_admin_wildcard(): void
    {
        $boardGrants = RolePermissionGrants::MAP['board'];
        foreach (['app.app.access', 'app.launcher.access', 'app.portal.access', 'app.finance.access', 'app.calendar.access'] as $permission) {
            self::assertContains($permission, $boardGrants, 'Board retains its approved Workspace, Portal, Calendar and Finance entry.');
        }
        foreach (['app.admin.access', 'app.hr.access', 'app.arna.access'] as $restricted) {
            self::assertNotContains($restricted, $boardGrants, 'Board must not receive unapproved Administration, HR or ARNA AI entry.');
        }
        self::assertNotContains('*', $boardGrants);

        foreach (['file.list', 'file.view', 'file.download'] as $tenantWideFilePermission) {
            self::assertNotContains($tenantWideFilePermission, $boardGrants, 'Board must not enumerate or read arbitrary tenant files.');
        }
        $boardDocumentGrants = \\MaaleArna\\Arna\\Core\\Domains\\Documents\\Database\\Seeders\\DocumentsRolePermissionGrants::MAP['board'];
        foreach (['documents.view', 'documents.review', 'documents.approve', 'documents.sign'] as $documentPermission) {
            self::assertContains($documentPermission, $boardDocumentGrants, 'Board retains its explicitly governed document workflow capabilities.');
        }

        foreach (['president', 'ceo', 'tenant_admin'] as $role) {
            $grants = RolePermissionGrants::MAP[$role];
            foreach ([
                'app.app.access',
                'app.launcher.access',
                'app.portal.access',
                'app.finance.access',
                'app.calendar.access',
                'app.admin.access',
                'app.hr.access',
                'app.arna.access',
            ] as $applicationPermission) {
                self::assertContains($applicationPermission, $grants, $role);
            }
            self::assertNotContains('*', $grants, $role);
        }
    }

    #[Test]
    public function shareholders_do_not_receive_whole_admin_finance_hr_or_ai_application_access(): void
    {
        $grants = RolePermissionGrants::MAP['shareholder'];

        foreach ([
            'app.admin.access',
            'app.finance.access',
            'app.hr.access',
            'app.arna.access',
        ] as $restrictedApplicationPermission) {
            self::assertNotContains($restrictedApplicationPermission, $grants);
        }

        foreach (['file.list', 'file.view', 'file.download'] as $tenantWideFilePermission) {
            self::assertNotContains($tenantWideFilePermission, $grants, 'Shareholders must not enumerate or read arbitrary tenant files.');
        }
    }

    #[Test]
    public function finance_manager_and_cashier_are_workspace_and_finance_scoped(): void
    {
        foreach (['finance_manager', 'cashier'] as $role) {
            $grants = RolePermissionGrants::MAP[$role];
            self::assertContains('app.app.access', $grants);
            self::assertContains('app.launcher.access', $grants);
            self::assertContains('app.finance.access', $grants);
            self::assertNotContains('app.admin.access', $grants);
            self::assertNotContains('app.hr.access', $grants);
        }
    }

    #[Test]
    public function personal_notifications_and_published_announcements_are_readable_without_publish_authority(): void
    {
        foreach ([
            'manager',
            'finance_manager',
            'hr_manager',
            'shareholder',
            'board',
            'president',
            'secretary',
            'cashier',
            'ceo',
        ] as $role) {
            $grants = RolePermissionGrants::MAP[$role];
            self::assertContains('notifications.view', $grants, $role);
            self::assertContains('announcement.view', $grants, $role);
            if ($role !== 'president') {
                self::assertNotContains('announcement.publish', $grants, $role);
            }
        }
    }

    #[Test]
    public function cfo_and_cashier_keep_only_their_defined_finance_permissions(): void
    {
        self::assertContains('app.finance.access', RolePermissionGrants::MAP['finance_manager']);
        self::assertContains('finance.journal.post', RolePermissionGrants::MAP['finance_manager']);
        self::assertContains('finance.report.view', RolePermissionGrants::MAP['finance_manager']);
        self::assertContains('finance.governance_settlement.execute', RolePermissionGrants::MAP['cashier']);
        self::assertNotContains('finance.journal.post', RolePermissionGrants::MAP['cashier']);
        self::assertNotContains('finance.report.view', RolePermissionGrants::MAP['cashier']);
    }

    #[Test]
    public function platform_and_tenant_administrators_keep_their_explicit_scope_based_matrix(): void
    {
        self::assertContains('scope:global', RolePermissionGrants::MAP['platform_admin']);
        self::assertContains('scope:tenant', RolePermissionGrants::MAP['platform_admin']);
        self::assertContains('scope:tenant', RolePermissionGrants::MAP['tenant_admin']);
        self::assertSame(['*'], RolePermissionGrants::MAP['super_admin']);
    }

}
