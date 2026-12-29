<?php

declare(strict_types=1);

namespace Tests\Unit;

use Database\Seeders\Data\PermissionCatalogue;
use Database\Seeders\Data\RolePermissionGrants;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TenantAccessPermissionSeederTest extends TestCase
{
    #[Test]
    public function tenant_access_permissions_are_tenant_scoped_and_granted_to_tenant_admin(): void
    {
        $expected = [
            'platform.access.assignments.read',
            'platform.access.assignments.manage',
            'platform.access.overrides.manage',
            'platform.access.audit.read',
        ];

        $rows = [];
        foreach (PermissionCatalogue::ROWS as $row) {
            $rows[$row['slug']] = $row;
        }

        foreach ($expected as $slug) {
            self::assertArrayHasKey($slug, $rows, "Missing permission catalogue row: {$slug}");
            self::assertSame('tenant', $rows[$slug]['scope'], "Permission must be tenant-scoped: {$slug}");
            self::assertTrue($rows[$slug]['is_system'], "Permission must be system-managed: {$slug}");
            self::assertContains($slug, RolePermissionGrants::MAP['tenant_admin'], "Tenant admin grant missing: {$slug}");
        }
    }
}
