<?php

declare(strict_types=1);

namespace Tests\Unit;

use Database\Seeders\Data\PermissionCatalogue;
use Database\Seeders\Data\RolePermissionGrants;
use PHPUnit\Framework\TestCase;

final class CommunicationRoleGrantTest extends TestCase
{
    public function test_workspace_roles_receive_personal_communications_read_access(): void
    {
        foreach (['shareholder', 'board', 'ceo', 'tenant_admin', 'platform_admin'] as $role) {
            self::assertContains('notifications.view', RolePermissionGrants::MAP[$role], $role);
            self::assertContains('announcement.view', RolePermissionGrants::MAP[$role], $role);
            foreach (['communications.conversation.create', 'communications.message.send', 'communications.group.manage'] as $permission) {
                self::assertContains($permission, RolePermissionGrants::MAP[$role], $role.' '.$permission);
            }
        }
    }

    public function test_messaging_capabilities_are_registered_as_tenant_scoped_permissions(): void
    {
        $permissions = array_column(PermissionCatalogue::ROWS, null, 'slug');

        foreach (['communications.conversation.create', 'communications.message.send', 'communications.group.manage'] as $slug) {
            self::assertArrayHasKey($slug, $permissions);
            self::assertSame('communications', $permissions[$slug]['category']);
            self::assertSame('tenant', $permissions[$slug]['scope']);
        }
    }

    public function test_super_admin_retains_platform_wildcard_access(): void
    {
        self::assertContains('*', RolePermissionGrants::MAP['super_admin']);
    }
}
