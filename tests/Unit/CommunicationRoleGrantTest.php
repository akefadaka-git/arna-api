<?php

declare(strict_types=1);

namespace Tests\Unit;

use Database\Seeders\Data\RolePermissionGrants;
use PHPUnit\Framework\TestCase;

final class CommunicationRoleGrantTest extends TestCase
{
    public function test_workspace_roles_receive_personal_communications_read_access(): void
    {
        foreach (['shareholder', 'board', 'ceo', 'tenant_admin', 'platform_admin'] as $role) {
            self::assertContains('notifications.view', RolePermissionGrants::MAP[$role], $role);
            self::assertContains('announcement.view', RolePermissionGrants::MAP[$role], $role);
        }
    }

    public function test_super_admin_retains_platform_wildcard_access(): void
    {
        self::assertContains('*', RolePermissionGrants::MAP['super_admin']);
    }
}
