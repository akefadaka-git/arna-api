<?php

declare(strict_types=1);

namespace Tests\Unit;

use Database\Seeders\Data\RoleCatalogue;
use Database\Seeders\Data\RolePermissionGrants;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class ShareholderRoleLeastPrivilegeTest extends TestCase
{
    #[Test]
    public function shareholder_role_has_personal_task_crud_without_tenant_wide_task_authority(): void
    {
        $grants = RolePermissionGrants::MAP['shareholder'];

        foreach (['task.view', 'task.create', 'task.update'] as $permission) {
            $this->assertContains($permission, $grants);
        }

        foreach ([
            'task.view_all',
            'task.assign',
            'shareholder.view',
            'shareholder.create',
            'shareholder.update',
            'shareholder.delete',
            'finance.entity.manage',
            'governance.proxy.approve',
        ] as $permission) {
            $this->assertNotContains($permission, $grants);
        }

        foreach (['shareholder.view_own', 'share_holding.view_own', 'certificate.view_own'] as $permission) {
            $this->assertContains($permission, RolePermissionGrants::WILDCARD_EXCLUSIONS);
            $this->assertNotContains($permission, $grants);
        }
    }

    #[Test]
    public function canonical_role_catalogue_contains_the_eighteen_role_baseline(): void
    {
        $roles = RoleCatalogue::ROWS;

        $this->assertCount(18, $roles);
        foreach (['cfo', 'department_head', 'committee_chair'] as $role) {
            $this->assertArrayHasKey($role, $roles);
        }
        $this->assertArrayHasKey('shareholder', $roles);
    }
}
