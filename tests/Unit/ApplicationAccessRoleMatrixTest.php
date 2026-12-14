<?php

declare(strict_types=1);

namespace Tests\Unit;

use Database\Seeders\Data\RolePermissionGrants;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ApplicationAccessRoleMatrixTest extends TestCase
{
    #[Test]
    public function ceo_and_board_can_enter_workspace_without_expanding_shareholder_access(): void
    {
        foreach (['ceo', 'board'] as $role) {
            self::assertContains('app.app.access', RolePermissionGrants::MAP[$role]);
            self::assertContains('app.portal.access', RolePermissionGrants::MAP[$role]);
        }

        self::assertNotContains('app.app.access', RolePermissionGrants::MAP['shareholder']);
        self::assertContains('app.portal.access', RolePermissionGrants::MAP['shareholder']);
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
