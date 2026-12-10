<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use RuntimeException;

/**
 * Grants the corporate public-content lifecycle permission to platform_admin.
 *
 * This is deliberately narrower than rerunning the complete role grant map:
 * it changes only the platform_admin -> public-content.review relationship.
 * It is safe to rerun and does not modify user-role assignments.
 */
final class CorporateSiteAdminRolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        $role = Role::query()->where('slug', 'platform_admin')->first();
        if ($role === null) {
            throw new RuntimeException('CorporateSiteAdminRolePermissionSeeder requires the platform_admin role to exist.');
        }
        if ($role->scope !== 'platform') {
            throw new RuntimeException('CorporateSiteAdminRolePermissionSeeder requires a platform-scoped platform_admin role.');
        }

        $permission = Permission::query()->where('slug', 'public-content.review')->first();
        if ($permission === null) {
            throw new RuntimeException('CorporateSiteAdminRolePermissionSeeder requires the public-content.review permission to exist.');
        }
        if ($permission->scope !== 'global') {
            throw new RuntimeException('CorporateSiteAdminRolePermissionSeeder requires public-content.review to be global-scoped.');
        }

        $role->givePermissionTo($permission);
    }
}
