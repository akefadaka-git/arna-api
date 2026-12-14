<?php

declare(strict_types=1);

namespace Tests\\Unit;

use MaaleArna\\Arna\\Core\\Auth\\Models\\User;
use MaaleArna\\Arna\\Core\\Authorization\\Services\\AuthorizationService;
use MaaleArna\\Arna\\Core\\Calendar\\Services\\CalendarTaskDeadlineAdapter;
use MaaleArna\\Arna\\Core\\Domains\\Task\\Services\\TaskService;
use MaaleArna\\Arna\\Core\\Tenancy\\Services\\TenantContextService;
use PHPUnit\\Framework\\TestCase;

final class CalendarTaskDeadlineAdapterTest extends TestCase
{
    public function test_task_projection_fails_closed_without_task_view_permission(): void
    {
        $actor = $this->createMock(User::class);
        $authorization = $this->createMock(AuthorizationService::class);
        $tenantContext = $this->createMock(TenantContextService::class);
        $tenantContext->expects(self::once())->method('getTenantId')->willReturn(7);
        $authorization->expects(self::once())->method('hasPermission')
            ->with('task.view', $actor, 7)->willReturn(false);

        $tasks = new TaskService($tenantContext, $authorization);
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
        $tenantContext = $this->createMock(TenantContextService::class);
        $tenantContext->expects(self::once())->method('getTenantId')->willReturn(null);
        $authorization->expects(self::never())->method('hasPermission');

        $tasks = new TaskService($tenantContext, $authorization);
        $result = (new CalendarTaskDeadlineAdapter($tasks, $authorization, $tenantContext))
            ->project($actor, '2026-12-01', '2026-12-31', '2026-12-14');

        self::assertFalse($result['available']);
        self::assertSame('task_view_permission_required', $result['reason']);
        self::assertCount(0, $result['deadlines']);
        self::assertCount(0, $result['overdue']);
    }
}
