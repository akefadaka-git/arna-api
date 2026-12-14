<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Calendar\Services\CalendarTaskDeadlineAdapter;
use MaaleArna\Arna\Core\Domains\Task\Services\TaskService;
use MaaleArna\Arna\Core\Tenancy\Models\Tenant;
use MaaleArna\Arna\Core\Tenancy\Models\TenantMembership;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use Tests\TestCase;

final class CalendarTaskDeadlineAdapterTest extends TestCase
{
    use RefreshDatabase;

    private function tenantMember(): array
    {
        $tenant = Tenant::factory()->create(['is_active' => true]);
        $actor = User::factory()->create(['is_active' => true]);
        $actor->tenants()->attach($tenant->id, [
            'status' => TenantMembership::STATUS_ACTIVE,
        ]);
        $tenantContext = app(TenantContextService::class);
        $tenantContext->setTenantById($tenant->id);

        return [$tenant, $actor, $tenantContext];
    }

    public function test_task_projection_requires_task_view_and_returns_task_owned_projection(): void
    {
        [$tenant, $actor, $tenantContext] = $this->tenantMember();
        $authorization = $this->createMock(AuthorizationService::class);
        $authorization->method('hasPermission')->willReturnCallback(
            static fn (string $permission): bool => match ($permission) {
                'task.view' => true,
                'task.view_all' => false,
                default => false,
            },
        );
        $this->app->instance(AuthorizationService::class, $authorization);

        $tasks = app(TaskService::class);
        $tasks->create($actor, [
            'task_scope' => 'personal',
            'title' => 'Upcoming deadline',
            'due_on' => '2026-12-20',
        ]);
        $tasks->create($actor, [
            'task_scope' => 'personal',
            'title' => 'Overdue task',
            'due_on' => '2026-12-10',
        ]);

        $result = (new CalendarTaskDeadlineAdapter($tasks, $authorization, $tenantContext))
            ->project($actor, '2026-12-01', '2026-12-31', '2026-12-14');

        self::assertTrue($result['available']);
        self::assertCount(1, $result['deadlines']);
        self::assertSame('2026-12-20', $result['deadlines']->first()->due_on->format('Y-m-d'));
        self::assertCount(1, $result['overdue']);
        self::assertSame('2026-12-10', $result['overdue']->first()->due_on->format('Y-m-d'));
    }

    public function test_task_projection_fails_closed_without_task_view_permission(): void
    {
        [$tenant, $actor, $tenantContext] = $this->tenantMember();
        $authorization = $this->createMock(AuthorizationService::class);
        $authorization->expects(self::once())->method('hasPermission')
            ->with('task.view', $actor, $tenant->id)->willReturn(false);
        $this->app->instance(AuthorizationService::class, $authorization);
        $tasks = app(TaskService::class);

        $result = (new CalendarTaskDeadlineAdapter($tasks, $authorization, $tenantContext))
            ->project($actor, '2026-12-01', '2026-12-31', '2026-12-14');

        self::assertFalse($result['available']);
        self::assertSame('task_view_permission_required', $result['reason']);
        self::assertCount(0, $result['deadlines']);
        self::assertCount(0, $result['overdue']);
    }

    public function test_task_projection_fails_closed_without_tenant_context(): void
    {
        $actor = $this->createMock(User::class);
        $authorization = $this->createMock(AuthorizationService::class);
        $authorization->expects(self::never())->method('hasPermission');
        $tenantContext = $this->createMock(TenantContextService::class);
        $tenantContext->expects(self::once())->method('getTenantId')->willReturn(null);

        $result = (new CalendarTaskDeadlineAdapter(app(TaskService::class), $authorization, $tenantContext))
            ->project($actor, '2026-12-01', '2026-12-31', '2026-12-14');

        self::assertFalse($result['available']);
        self::assertSame('task_view_permission_required', $result['reason']);
        self::assertCount(0, $result['deadlines']);
        self::assertCount(0, $result['overdue']);
    }
}
