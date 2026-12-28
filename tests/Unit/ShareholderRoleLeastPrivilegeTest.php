<?php

declare(strict_types=1);

namespace Tests\Unit;

use Database\Seeders\Data\RolePermissionGrants;
use MaaleArna\Arna\Core\Domains\Governance\Database\Seeders\GovernanceRolesSeeder;
use MaaleArna\Arna\Core\Domains\Shareholder\Database\Seeders\ShareholderRolesSeeder;
use MaaleArna\Arna\Core\Domains\Wallet\Database\Seeders\WalletRolesSeeder;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Tests\TestCase;

final class ShareholderRoleLeastPrivilegeTest extends TestCase
{
    #[Test]
    public function shareholder_workspace_access_is_limited_to_personal_and_published_surfaces(): void
    {
        $grants = RolePermissionGrants::MAP['shareholder'];

        foreach ([
            'app.app.access',
            'app.launcher.access',
            'notifications.view',
            'announcement.view',
            'app.calendar.access',
            'calendar.view',
            'app.portal.access',
            'user.profile.view',
        ] as $permission) {
            self::assertContains($permission, $grants);
        }

        foreach ([
            'file.list', 'file.view', 'file.download',
            'task.create', 'task.update',
            'app.admin.access', 'app.finance.access', 'app.hr.access', 'app.arna.access',
            'finance.account.view', 'finance.journal.view', 'finance.journal.post',
            'governance.election.manage', 'governance.meeting.view',
        ] as $restricted) {
            self::assertNotContains($restricted, $grants, $restricted);
        }
    }

    #[Test]
    public function shareholder_domain_permissions_are_own_scoped(): void
    {
        $matrix = (new ReflectionClass(ShareholderRolesSeeder::class))->getConstant('ROLE_PERMISSIONS');
        $permissions = $matrix['shareholder'] ?? [];

        foreach (['shareholder.view_own', 'share_holding.view_own', 'certificate.view_own'] as $permission) {
            self::assertContains($permission, $permissions);
        }

        foreach (['shareholder.view', 'shareholding.view', 'certificate.view', 'shareholder.update'] as $restricted) {
            self::assertNotContains($restricted, $permissions);
        }
    }

    #[Test]
    public function shareholder_wallet_permissions_are_own_scoped(): void
    {
        $matrix = (new ReflectionClass(WalletRolesSeeder::class))->getConstant('ROLE_PERMISSIONS');
        $permissions = $matrix['shareholder'] ?? [];

        self::assertContains('wallet.view_own', $permissions);
        self::assertContains('wallet.statement.view_own', $permissions);
        self::assertNotContains('wallet.view', $permissions);
        self::assertNotContains('wallet.adjust', $permissions);
        self::assertNotContains('wallet.transaction.create', $permissions);
    }

    #[Test]
    public function shareholder_governance_access_is_read_only_and_own_proxy_scoped(): void
    {
        $matrix = (new ReflectionClass(GovernanceRolesSeeder::class))->getConstant('ROLE_PERMISSIONS');
        $permissions = $matrix['shareholder'] ?? [];

        foreach ([
            'app.governance.access',
            'governance.view',
            'governance.body.view',
            'governance.proxy.view_own',
            'governance.proxy.create_own',
        ] as $permission) {
            self::assertContains($permission, $permissions);
        }

        foreach ([
            'governance.body.manage',
            'governance.meeting.view',
            'governance.proxy.view',
            'governance.proxy.manage',
            'governance.election.manage',
        ] as $restricted) {
            self::assertNotContains($restricted, $permissions);
        }
    }
}
