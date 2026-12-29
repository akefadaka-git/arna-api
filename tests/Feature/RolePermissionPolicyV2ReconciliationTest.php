<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use MaaleArna\Arna\Core\Authorization\Events\RolePermissionsChanged;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use Tests\TestCase;

final class RolePermissionPolicyV2ReconciliationTest extends TestCase
{
    use RefreshDatabase;

    public function test_policy_v2_detaches_only_denied_legacy_grants_and_dispatches_cache_invalidation(): void
    {
        Event::fake([RolePermissionsChanged::class]);

        $roleSlugs = ['manager', 'cashier', 'president', 'ceo', 'coo', 'auditor', 'committee', 'cfo', 'department_head', 'committee_chair'];
        $roles = [];
        foreach ($roleSlugs as $slug) {
            $roles[$slug] = Role::create([
                'slug' => $slug,
                'name' => ucfirst(str_replace('_', ' ', $slug)),
                'scope' => 'tenant',
                'is_active' => true,
            ]);
        }

        $deniedSlugs = [];
        foreach ($roleSlugs as $slug) {
            $deniedSlugs = array_merge(
                $deniedSlugs,
                RolePermissionSeeder::POLICY_V2_REVOKED_GRANTS[$slug] ?? [],
            );
        }
        $deniedSlugs = array_values(array_unique($deniedSlugs));

        $permissions = [];
        foreach ($deniedSlugs as $slug) {
            $permissions[$slug] = Permission::factory()->create([
                'slug' => $slug,
                'scope' => str_starts_with($slug, 'app.') ? 'application' : 'tenant',
                'tenant_id' => null,
                'is_active' => true,
            ]);
        }

        $unrelated = Permission::factory()->create([
            'slug' => 'policy-v2.unrelated-domain-grant',
            'scope' => 'tenant',
            'tenant_id' => null,
            'is_active' => true,
        ]);
        foreach ($roles as $role) {
            $role->permissions()->attach($unrelated->id);
            foreach ($permissions as $permission) {
                $role->permissions()->attach($permission->id);
            }
        }

        app(RolePermissionSeeder::class)->seed($roles, $permissions + [
            $unrelated->slug => $unrelated,
        ]);

        foreach ($roles as $role) {
            $this->assertDatabaseHas('role_has_permissions', [
                'role_id' => $role->id,
                'permission_id' => $unrelated->id,
            ]);

            foreach (RolePermissionSeeder::POLICY_V2_REVOKED_GRANTS[$role->slug] as $deniedSlug) {
                $permission = $permissions[$deniedSlug] ?? null;
                if ($permission !== null) {
                    $this->assertDatabaseMissing('role_has_permissions', [
                        'role_id' => $role->id,
                        'permission_id' => $permission->id,
                    ]);
                }
            }
        }

        Event::assertDispatched(RolePermissionsChanged::class);
    }
}
