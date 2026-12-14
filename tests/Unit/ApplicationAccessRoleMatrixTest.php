<?php

declare(strict_types=1);

namespace Tests\Unit;

use Database\Seeders\Data\RolePermissionGrants;
use MaaleArna\Arna\Core\Domains\Wallet\Database\Seeders\WalletRolesSeeder;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ApplicationAccessRoleMatrixTest extends TestCase
{
    #[Test]
    public function ceo_board_and_shareholders_can_enter_their_authorized_application_shells(): void
    {
        foreach (['ceo', 'board'] as $role) {
            self::assertContains('app.app.access', RolePermissionGrants::MAP[$role]);
            self::assertContains('app.portal.access', RolePermissionGrants::MAP[$role]);
        }

        self::assertContains('app.app.access', RolePermissionGrants::MAP['shareholder']);
        self::assertContains('app.launcher.access', RolePermissionGrants::MAP['shareholder']);
        self::assertContains('app.portal.access', RolePermissionGrants::MAP['shareholder']);
    }

    #[Test]
    public function shareholder_can_open_portal_and_workspace_launcher_without_admin_or_finance_access(): void
    {
        self::assertContains('app.portal.access', RolePermissionGrants::MAP['shareholder']);
        self::assertContains('app.app.access', RolePermissionGrants::MAP['shareholder']);
        self::assertContains('app.launcher.access', RolePermissionGrants::MAP['shareholder']);
        self::assertNotContains('app.finance.access', RolePermissionGrants::MAP['shareholder']);
        self::assertNotContains('app.admin.access', RolePermissionGrants::MAP['shareholder']);
    }

    #[Test]
    public function shareholder_wallet_permissions_are_limited_to_own_wallet_and_statement(): void
    {
        $reflection = new \ReflectionClass(WalletRolesSeeder::class);
        $rolePermissions = $reflection->getReflectionConstant('ROLE_PERMISSIONS')->getValue();

        self::assertContains('wallet.view_own', $rolePermissions['shareholder']);
        self::assertContains('wallet.statement.view_own', $rolePermissions['shareholder']);
        self::assertNotContains('wallet.view', $rolePermissions['shareholder']);
        self::assertNotContains('wallet.open', $rolePermissions['shareholder']);
        self::assertNotContains('wallet.adjust', $rolePermissions['shareholder']);
        self::assertNotContains('wallet.payment.record', $rolePermissions['shareholder']);
    }

    #[Test]
    public function ceo_keeps_existing_finance_and_administration_application_access(): void
    {
        self::assertContains('app.finance.access', RolePermissionGrants::MAP['ceo']);
        self::assertContains('app.admin.access', RolePermissionGrants::MAP['ceo']);
        self::assertContains('app.portal.access', RolePermissionGrants::MAP['ceo']);
        self::assertNotContains('app.admin.access', RolePermissionGrants::MAP['board']);
        self::assertNotContains('app.admin.access', RolePermissionGrants::MAP['shareholder']);
    }
}
