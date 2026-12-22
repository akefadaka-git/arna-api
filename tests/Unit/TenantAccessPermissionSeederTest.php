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
    public function tenant_access_permissions_are_canonical_and_granted_to_tenant_admin(): void
    {
        $expected = [
            'platform.access.assignments.read',
            'platform.access.assignments.manage',
            'platform.access.overrides.manage',
            'platform.access.audit.read',
            'platform.access.memberships.read',
            'platform.access.memberships.manage',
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

        $slugs = array_column(PermissionCatalogue::ROWS, 'slug');
        self::assertCount(count($slugs), array_unique($slugs), 'Permission catalogue slugs must remain unique.');
    }
}
