<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Calendar\\Services;

use MaaleArna\\Arna\\Core\\Auth\\Models\\User;
use MaaleArna\\Arna\\Core\\Authorization\\Services\\AuthorizationService;
use MaaleArna\\Arna\\Core\\Domains\\Task\\Services\\TaskService;
use MaaleArna\\Arna\\Core\\Tenancy\\Services\\TenantContextService;

/**
 * Read-only bridge from the Task owning domain into Calendar dashboard cards.
 * It requires task.view and delegates record-level visibility to TaskService.
 */
final class CalendarTaskDeadlineAdapter
{
    public function __construct(
        private readonly TaskService $tasks,
        private readonly AuthorizationService $authorization,
        private readonly TenantContextService $tenantContext,
    ) {
    }

    public function project(User $actor, string $from, string $to, string $today): array
    {
        $tenantId = $this->tenantContext->getTenantId();
        if ($tenantId === null || !$this->authorization->hasPermission('task.view', $actor, $tenantId)) {
            return [
                'available' => false,
                'reason' => 'task_view_permission_required',
                'deadlines' => collect(),
                'overdue' => collect(),
            ];
        }

        $projection = $this->tasks->calendarDashboardProjection($actor, $from, $to, $today);

        return [
            'available' => true,
            'deadlines' => $projection['deadlines'],
            'overdue' => $projection['overdue'],
        ];
    }
}
