<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Models\Permission;
use MaaleArna\Arna\Core\Authorization\Services\DataScopeDecision;
use MaaleArna\Arna\Core\Authorization\Services\DataScopePolicyResolver;
use MaaleArna\Arna\Core\Domains\Task\Services\TaskService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use Tests\TestCase;

final class TaskServiceDataScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_unconfigured_scope_preserves_existing_task_view_all_behavior(): void
    {
        [$actor, $tenant] = $this->fixture();
        $this->grant($actor, 'task.view_all');
        $this->task($actor, $tenant, $actor->id, $actor->id, 'Own task');
        $other = User::factory()->create(['is_active' => true]);
        $this->task($actor, $tenant, $other->id, $other->id, 'Other task');
        $this->assertSame(2, $this->service($tenant)->tasks($actor)->total());
    }

    public function test_own_scope_is_applied_before_pagination(): void
    {
        [$actor, $tenant, $permission] = $this->fixture();
        $this->grant($actor, 'task.view_all');
        $this->policy($actor, $tenant, $permission, 'own');
        $this->task($actor, $tenant, $actor->id, $actor->id, 'Own task');
        $other = User::factory()->create(['is_active' => true]);
        $this->task($actor, $tenant, $other->id, $other->id, 'Other task');
        $page = $this->service($tenant)->tasks($actor);
        $this->assertSame(1, $page->total());
        $this->assertSame([$actor->id], $page->getCollection()->pluck('created_by')->all());
    }

    public function test_deny_overrides_allow_and_excludes_rows_before_pagination(): void
    {
        [$actor, $tenant, $permission] = $this->fixture();
        $this->grant($actor, 'task.view_all');
        $this->policy($actor, $tenant, $permission, 'tenant', 'allow');
        $this->policy($actor, $tenant, $permission, 'own', 'deny');
        $this->task($actor, $tenant, $actor->id, $actor->id, 'Denied own task');
        $other = User::factory()->create(['is_active' => true]);
        $this->task($actor, $tenant, $other->id, $other->id, 'Other task');
        $page = $this->service($tenant)->tasks($actor);
        $this->assertSame(1, $page->total());
        $this->assertSame([$other->id], $page->getCollection()->pluck('created_by')->all());
    }

    public function test_unimplemented_department_scope_fails_closed_for_task_resource(): void
    {
        [$actor, $tenant, $permission] = $this->fixture();
        $this->grant($actor, 'task.view_all');
        $this->policy($actor, $tenant, $permission, 'department');
        $this->task($actor, $tenant, $actor->id, $actor->id, 'No department metadata');
        $this->assertSame(0, $this->service($tenant)->tasks($actor)->total());
    }

    public function test_inactive_membership_denies_task_rows_even_with_tenant_allow(): void
    {
        [$actor, $tenant, $permission] = $this->fixture();
        $this->grant($actor, 'task.view_all');
        $this->policy($actor, $tenant, $permission, 'tenant');
        DB::table('tenant_memberships')->where('user_id', $actor->id)
            ->where('tenant_id', $tenant->id)->update(['status' => 'inactive']);
        $this->task($actor, $tenant, $actor->id, $actor->id, 'Inactive membership task');
        $this->assertSame(0, $this->service($tenant)->tasks($actor)->total());
    }

    public function test_resolver_distinguishes_not_configured_from_deny(): void
    {
        [$actor, $tenant] = $this->fixture();
        $resolver = app(DataScopePolicyResolver::class);
        $this->assertSame(DataScopeDecision::NOT_CONFIGURED, $resolver->decision(
            $actor, 'task.view_all', (int) $tenant->id, ['record_tenant_id' => $tenant->id]
        ));
        $this->assertSame(DataScopeDecision::DENY, $resolver->decision(
            $actor, 'task.view_all', (int) $tenant->id + 1, ['record_tenant_id' => (int) $tenant->id + 1]
        ));
    }

    private function fixture(): array
    {
        $actor = User::factory()->create(['is_active' => true]);
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor->tenants()->attach($tenant->id, ['joined_at' => now(), 'status' => 'active']);
        $permission = Permission::factory()->create([
            'slug' => 'task.view_all', 'scope' => 'tenant', 'tenant_id' => $tenant->id,
            'application_id' => null, 'is_active' => true, 'is_system' => false,
        ]);
        return [$actor, $tenant, $permission];
    }

    private function grant(User $user, string $slug): void
    {
        $permission = Permission::query()->where('slug', $slug)->firstOrFail();
        $user->permissions()->attach($permission->id, ['assigned_at' => now(), 'assigned_by' => $user->id]);
    }

    private function policy(User $user, Tenant $tenant, Permission $permission, string $scope, string $effect = 'allow'): void
    {
        DB::table('access_data_scope_policies')->insert([
            'permission_id' => $permission->id, 'tenant_id' => $tenant->id,
            'subject_type' => 'user', 'subject_id' => $user->id, 'scope' => $scope,
            'effect' => $effect, 'reason' => 'Task data-scope regression',
            'created_by' => $user->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function task(User $actor, Tenant $tenant, int $creatorId, int $assigneeId, string $title): void
    {
        DB::table('tasks')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'task_scope' => 'shared',
            'title' => $title, 'status' => 'todo', 'priority' => 'normal',
            'progress_percent' => 0, 'created_by' => $creatorId,
            'assigned_to_user_id' => $assigneeId, 'updated_by' => $actor->id,
            'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function service(Tenant $tenant): TaskService
    {
        app(TenantContextService::class)->setTenantById($tenant->id);
        return app(TaskService::class);
    }
}
