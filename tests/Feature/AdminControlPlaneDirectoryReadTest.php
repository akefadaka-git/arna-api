<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Models\TenantMembership;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AdminControlPlaneDirectoryReadTest extends TestCase
{
    use RefreshDatabase;

    private function grantThroughPlatformRole(User $user, string $slug): void
    {
        $permission = Permission::query()->firstOrCreate(
            ['slug' => $slug],
            [
                'name_am' => 'የሙከራ ፈቃድ',
                'name_en' => 'Test Permission',
                'category' => 'platform_admin',
                'scope' => 'global',
                'is_active' => true,
                'is_system' => false,
            ],
        );
        $role = Role::query()->create([
            'name_am' => 'የሙከራ ሚና',
            'name_en' => 'Test Platform Role',
            'slug' => 'test-platform-' . Str::uuid(),
            'scope' => 'platform',
            'is_active' => true,
        ]);
        $role->permissions()->attach($permission->id);
        $user->roles()->attach($role->id);
    }

    public function test_global_identity_read_lists_users_without_exposing_authentication_secrets(): void
    {
        $actor = User::factory()->create();
        $target = User::factory()->create();
        $this->grantThroughPlatformRole($actor, 'platform.identity.read');

        $this->actingAs($actor, 'sanctum')
            ->getJson('/api/admin/platform/identity/users?per_page=10')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.total', 2)
            ->assertJsonFragment(['id' => $target->id, 'email' => $target->email])
            ->assertJsonMissingPath('data.data.0.password')
            ->assertJsonMissingPath('data.data.0.remember_token');
    }

    public function test_global_rbac_read_lists_permissions_and_roles(): void
    {
        $actor = User::factory()->create();
        $this->grantThroughPlatformRole($actor, 'platform.rbac.read');
        $permission = Permission::factory()->create([
            'slug' => 'directory.example.read',
            'scope' => 'global',
            'is_active' => true,
        ]);

        $this->actingAs($actor, 'sanctum')
            ->getJson('/api/admin/platform/rbac/permissions?search=directory.example.read')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonFragment(['slug' => $permission->slug]);

        $this->actingAs($actor, 'sanctum')
            ->getJson('/api/admin/platform/rbac/roles')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['data', 'current_page', 'last_page', 'total']]);
    }

    public function test_global_tenancy_read_lists_tenants_and_memberships_without_actor_membership(): void
    {
        $actor = User::factory()->create();
        $member = User::factory()->create();
        $tenant = Tenant::factory()->create();
        $this->grantThroughPlatformRole($actor, 'platform.tenancy.read');
        $tenant->users()->attach($member->id, [
            'status' => TenantMembership::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        $this->actingAs($actor, 'sanctum')
            ->getJson('/api/admin/platform/tenants')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonFragment(['id' => $tenant->id, 'slug' => $tenant->slug]);

        $this->actingAs($actor, 'sanctum')
            ->getJson('/api/admin/platform/tenants/' . $tenant->id . '/memberships')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.tenant.id', $tenant->id)
            ->assertJsonPath('data.memberships.total', 1)
            ->assertJsonPath('data.memberships.data.0.user_id', $member->id);
    }

    public function test_directory_reads_require_their_dedicated_permission_and_validate_pagination(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/admin/platform/identity/users')
            ->assertForbidden();

        $directPermission = Permission::factory()->create([
            'slug' => 'platform.identity.read',
            'scope' => 'global',
            'is_active' => true,
        ]);
        $user->permissions()->attach($directPermission->id);
        $this->actingAs($user, 'sanctum')
            ->getJson('/api/admin/platform/identity/users')
            ->assertForbidden();

        $this->grantThroughPlatformRole($user, 'platform.identity.read');

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/admin/platform/identity/users?per_page=101')
            ->assertUnprocessable();
    }
}
