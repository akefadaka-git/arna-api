<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\PlatformApplication;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantAccessManagementService;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use Tests\TestCase;

final class TenantScopedAssignmentAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_direct_and_group_role_assignments_are_effective_only_in_the_resolved_tenant(): void
    {
        $tenantA = Tenant::factory()->create(['is_active' => true]);
        $tenantB = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create(['is_active' => true]);
        $member = User::factory()->create(['is_active' => true]);

        foreach ([$tenantA, $tenantB] as $tenant) {
            foreach ([$actor, $member] as $user) {
                DB::table('tenant_memberships')->insert([
                    'tenant_id' => $tenant->id,
                    'user_id' => $user->id,
                    'status' => 'active',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        $directPermission = Permission::query()->create([
            'name_en' => 'Tenant A direct assignment permission',
            'slug' => 'tenant-a.direct.'.bin2hex(random_bytes(4)),
            'scope' => 'tenant',
            'tenant_id' => $tenantA->id,
            'is_active' => true,
        ]);
        $groupPermission = Permission::query()->create([
            'name_en' => 'Tenant A group assignment permission',
            'slug' => 'tenant-a.group.'.bin2hex(random_bytes(4)),
            'scope' => 'tenant',
            'tenant_id' => $tenantA->id,
            'is_active' => true,
        ]);
        $directRole = Role::query()->create([
            'name_en' => 'Tenant A direct role',
            'slug' => 'tenant-a-direct-'.bin2hex(random_bytes(4)),
            'scope' => 'tenant',
            'tenant_id' => $tenantA->id,
            'is_active' => true,
        ]);
        $groupRole = Role::query()->create([
            'name_en' => 'Tenant A group role',
            'slug' => 'tenant-a-group-'.bin2hex(random_bytes(4)),
            'scope' => 'tenant',
            'tenant_id' => $tenantA->id,
            'is_active' => true,
        ]);
        $directRole->permissions()->attach($directPermission->id, ['assigned_at' => now()]);
        $groupRole->permissions()->attach($groupPermission->id, ['assigned_at' => now()]);

        $context = app(TenantContextService::class);
        $context->setTenantById((int) $tenantA->id);
        $access = app(TenantAccessManagementService::class);
        $authorization = app(AuthorizationService::class);

        self::assertFalse($authorization->hasPermission($directPermission->slug, $member, (int) $tenantA->id));
        $access->assignUserRole((int) $member->id, (int) $directRole->id, (int) $actor->id, [
            'reason' => 'Approved direct tenant role assignment',
        ]);
        self::assertTrue($authorization->hasPermission($directPermission->slug, $member, (int) $tenantA->id));

        $group = $access->createGroup([
            'name' => 'Tenant A Group',
            'slug' => 'tenant-a-group-'.bin2hex(random_bytes(4)),
        ], (int) $actor->id);
        $access->addMember((int) $group->id, (int) $member->id, (int) $actor->id);
        $access->assignGroupRole((int) $group->id, (int) $groupRole->id, (int) $actor->id, [
            'reason' => 'Approved tenant group role assignment',
        ]);
        self::assertTrue($authorization->hasPermission($groupPermission->slug, $member, (int) $tenantA->id));

        $context->setTenantById((int) $tenantB->id);
        self::assertFalse($authorization->hasPermission($directPermission->slug, $member, (int) $tenantB->id));
        self::assertFalse($authorization->hasPermission($groupPermission->slug, $member, (int) $tenantB->id));
        $context->clearTenant();
    }

    public function test_application_permissions_require_the_exact_application_context(): void
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create(['is_active' => true]);
        $member = User::factory()->create(['is_active' => true]);
        foreach ([$actor, $member] as $user) {
            DB::table('tenant_memberships')->insert([
                'tenant_id' => $tenant->id,
                'user_id' => $user->id,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $application = PlatformApplication::factory()->create(['is_active' => true]);
        $otherApplication = PlatformApplication::factory()->create(['is_active' => true]);
        $permission = Permission::query()->create([
            'name_en' => 'Application-scoped tenant assignment permission',
            'slug' => 'tenant.application-scope.'.bin2hex(random_bytes(4)),
            'scope' => 'application',
            'tenant_id' => $tenant->id,
            'application_id' => $application->id,
            'is_active' => true,
        ]);
        $role = Role::query()->create([
            'name_en' => 'Application-scoped tenant assignment role',
            'slug' => 'tenant-application-scope-'.bin2hex(random_bytes(4)),
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);
        $role->permissions()->attach($permission->id, ['assigned_at' => now()]);

        $context = app(TenantContextService::class);
        $context->setTenantById((int) $tenant->id);
        app(TenantAccessManagementService::class)->assignUserRole(
            (int) $member->id,
            (int) $role->id,
            (int) $actor->id,
            ['reason' => 'Validate exact application scope'],
        );

        $authorization = app(AuthorizationService::class);
        self::assertFalse($authorization->hasPermission($permission->slug, $member, (int) $tenant->id));
        self::assertFalse($authorization->hasPermission($permission->slug, $member, (int) $tenant->id, $otherApplication->slug));
        self::assertTrue($authorization->hasPermission($permission->slug, $member, (int) $tenant->id, $application->slug));

        $context->clearTenant();
    }
}
