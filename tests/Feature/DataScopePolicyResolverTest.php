<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Models\Role;
use MaaleArna\Arna\Core\Authorization\Services\DataScopePolicyResolver;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use Tests\TestCase;

final class DataScopePolicyResolverTest extends TestCase
{
    use RefreshDatabase;

    public function test_own_scope_allows_only_the_users_own_record(): void
    {
        [$user, $tenant, $permission] = $this->fixture();
        DB::table('access_data_scope_policies')->insert([
            'permission_id' => $permission->id, 'tenant_id' => $tenant->id,
            'subject_type' => 'user', 'subject_id' => $user->id,
            'scope' => 'own', 'effect' => 'allow', 'reason' => 'Self-service',
            'created_by' => $user->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $resolver = app(DataScopePolicyResolver::class);
        $this->assertTrue($resolver->allows($user, $permission->slug, $tenant->id, [
            'record_tenant_id' => $tenant->id, 'record_owner_id' => $user->id,
        ]));
        $this->assertFalse($resolver->allows($user, $permission->slug, $tenant->id, [
            'record_tenant_id' => $tenant->id, 'record_owner_id' => $user->id + 100,
        ]));
    }

    public function test_deny_scope_policy_overrides_a_matching_allow_policy(): void
    {
        [$user, $tenant, $permission] = $this->fixture();
        foreach (['allow', 'deny'] as $effect) {
            DB::table('access_data_scope_policies')->insert([
                'permission_id' => $permission->id, 'tenant_id' => $tenant->id,
                'subject_type' => 'user', 'subject_id' => $user->id,
                'scope' => 'tenant', 'effect' => $effect, 'reason' => 'Policy test',
                'created_by' => $user->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->assertFalse(app(DataScopePolicyResolver::class)->allows(
            $user, $permission->slug, $tenant->id, ['record_tenant_id' => $tenant->id]
        ));
    }

    public function test_data_scope_resolver_fails_closed_without_active_tenant_membership(): void
    {
        [$user, $tenant, $permission] = $this->fixture();
        DB::table('tenant_memberships')->where('user_id', $user->id)
            ->where('tenant_id', $tenant->id)->update(['status' => 'inactive']);

        DB::table('access_data_scope_policies')->insert([
            'permission_id' => $permission->id, 'tenant_id' => $tenant->id,
            'subject_type' => 'user', 'subject_id' => $user->id,
            'scope' => 'tenant', 'effect' => 'allow', 'reason' => 'Policy test',
            'created_by' => $user->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertFalse(app(DataScopePolicyResolver::class)->allows(
            $user, $permission->slug, $tenant->id, ['record_tenant_id' => $tenant->id]
        ));
    }

    private function fixture(): array
    {
        $user = User::factory()->create(['is_active' => true]);
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $user->tenants()->attach($tenant->id, [
            'joined_at' => now(),
            'status' => 'active',
        ]);
        $permission = Permission::factory()->create([
            'slug' => 'shareholder.statement.view',
            'scope' => 'tenant',
            'tenant_id' => $tenant->id,
            'application_id' => null,
            'is_active' => true,
            'is_system' => false,
        ]);

        return [$user, $tenant, $permission];
    }
}
