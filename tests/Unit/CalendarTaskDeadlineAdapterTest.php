<?php

declare(strict_types=1);

namespace Tests\Unit;

use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Calendar\Services\CalendarTaskDeadlineAdapter;
use MaaleArna\Arna\Core\Domains\Task\Services\TaskService;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use PHPUnit\Framework\TestCase;

final class CalendarTaskDeadlineAdapterTest extends TestCase
{
    public function test_task_projection_requires_task_view_and_returns_task_owned_projection(): void
    {
        $actor = $this->createMock(User::class);
        $tasks = $this->createMock(TaskService::class);
        $authorization = $this->createMock(AuthorizationService::class);
        $tenantContext = $this->createMock(TenantContextService::class);
        $tenantContext->expects(self::once())->method('getTenantId')->willReturn(7);
        $authorization->expects(self::once())->method('hasPermission')
            ->with('task.view', $actor, 7)->willReturn(true);
        $expected = ['deadlines' => collect([(object) ['id' => 'due']]), 'overdue' => collect([(object) ['id' => 'late']])];
        $tasks->expects(self::once())->method('calendarDashboardProjection')
            ->with($actor, '2026-12-01', '2026-12-31', '2026-12-14')->willReturn($expected);

        $result = (new CalendarTaskDeadlineAdapter($tasks, $authorization, $tenantContext))
            ->project($actor, '2026-12-01', '2026-12-31', '2026-12-14');

        self::assertTrue($result['available']);
        self::assertSame($expected['deadlines'], $result['deadlines']);
        self::assertSame($expected['overdue'], $result['overdue']);
    }

    public function test_task_projection_fails_closed_without_task_view_permission(): void
    {
        $actor = $this->createMock(User::class);
        $tasks = $this->createMock(TaskService::class);
        $authorization = $this->createMock(AuthorizationService::class);
        $tenantContext = $this->createMock(TenantContextService::class);
        $tenantContext->expects(self::once())->method('getTenantId')->willReturn(7);
        $authorization->expects(self::once())->method('hasPermission')
            ->with('task.view', $actor, 7)->willReturn(false);
        $tasks->expects(self::never())->method('calendarDashboardProjection');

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
        $tasks = $this->createMock(TaskService::class);
        $authorization = $this->createMock(AuthorizationService::class);
        $tenantContext = $this->createMock(TenantContextService::class);
        $tenantContext->expects(self::once())->method('getTenantId')->willReturn(null);
        $authorization->expects(self::never())->method('hasPermission');
        $tasks->expects(self::never())->method('calendarDashboardProjection');

        $result = (new CalendarTaskDeadlineAdapter($tasks, $authorization, $tenantContext))
            ->project($actor, '2026-12-01', '2026-12-31', '2026-12-14');

        self::assertFalse($result['available']);
        self::assertSame('task_view_permission_required', $result['reason']);
        self::assertCount(0, $result['deadlines']);
        self::assertCount(0, $result['overdue']);
    }
}
