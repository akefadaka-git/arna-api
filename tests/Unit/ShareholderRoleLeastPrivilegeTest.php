<?php

declare(strict_types=1);

namespace Tests\Unit;

use Database\Seeders\Data\RolePermissionGrants;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class ShareholderRoleLeastPrivilegeTest extends TestCase
{
    #[Test]
    public function shareholder_role_has_personal_task_permissions_without_tenant_wide_authority(): void
    {
        $grants = RolePermissionGrants::MAP['shareholder'];

        foreach (['task.view', 'task.create', 'task.update'] as $permission) {
            self::assertContains($permission, $grants);
        }

        foreach ([
            'task.view_all',
            'task.assign',
            'shareholder.view',
            'shareholder.view_own',
            'shareholder.create',
            'shareholder.update',
            'shareholder.delete',
            'share_holding.view_own',
            'certificate.view_own',
            'finance.entity.manage',
            'governance.proxy.approve',
        ] as $permission) {
            self::assertNotContains($permission, $grants);
        }
    }
}
