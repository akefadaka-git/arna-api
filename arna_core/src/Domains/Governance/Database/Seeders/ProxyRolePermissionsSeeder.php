<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Database\Seeders;

use Illuminate\Database\Seeder;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use RuntimeException;

/**
 * Grants only shareholder self-service proxy permissions after the
 * Governance proxy permission catalogue has been registered.
 *
 * Review, verification, approval, rejection, suspension and revocation
 * remain assigned separately by GovernanceRolesSeeder.
 */
final class ProxyRolePermissionsSeeder extends Seeder
{
    private const PERMISSIONS = [
        'governance.proxy.view_own',
        'governance.proxy.create_own',
        'governance.proxy.update_own',
        'governance.proxy.submit',
    ];

    public function run(): void
    {
        $role = Role::query()->where('slug', 'shareholder')->first();
        if (!$role) {
            throw new RuntimeException('ProxyRolePermissionsSeeder requires the shareholder role.');
        }

        $permissions = Permission::query()
            ->whereIn('slug', self::PERMISSIONS)
            ->get(['id', 'slug'])
            ->keyBy('slug');

        $missing = array_diff(self::PERMISSIONS, array_keys($permissions->all()));
        if ($missing !== []) {
            throw new RuntimeException(
                'ProxyRolePermissionsSeeder requires ProxyPermissionsSeeder first; missing: '
                . implode(', ', $missing)
            );
        }

        $currentPermissionIds = $role->permissions()
            ->pluck('permissions.id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
        $targetPermissionIds = $permissions->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $role->syncPermissions(array_values(array_unique(
            array_merge($currentPermissionIds, $targetPermissionIds)
        )));
    }
}
