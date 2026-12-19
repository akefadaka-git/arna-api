<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Services\RoleAssignmentLifecycleService;
use Tests\TestCase;

final class RoleAssignmentPolicyContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_pivot_only_role_membership_fails_closed(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::factory()->create([
            'slug' => 'pivot-only-contract-role',
            'scope' => 'platform',
            'tenant_id' => null,
            'application_id' => null,
        ]);

        DB::table('user_has_roles')->insert([
            'user_id' => $user->id,
            'role_id' => $role->id,
            'assigned_at' => now(),
            'assigned_by' => $user->id,
        ]);

        $this->assertFalse($user->hasRole($role->slug));
    }

    public function test_canonical_lifecycle_assignment_authorizes_matching_role(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::factory()->create([
            'slug' => 'canonical-contract-role',
            'scope' => 'platform',
            'tenant_id' => null,
            'application_id' => null,
        ]);

        app(RoleAssignmentLifecycleService::class)->assign($user, $role, [
            'scope_type' => 'platform',
            'tenant_id' => null,
            'application_id' => null,
            'status' => 'active',
            'reason' => 'Authorization contract test.',
        ], $user);

        $this->assertTrue($user->hasRole($role->slug));
    }
}
