<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Calendar\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;

/**
 * Projects append-only Organization unit audit events into Calendar activity
 * panels. The Organization domain remains the owner of all source records.
 */
final class CalendarOrganizationActivityAdapter
{
    public function __construct(
        private readonly AuthorizationService $authorization,
        private readonly TenantContextService $tenantContext,
    ) {
    }

    public function project(User $actor, string $from, string $to): array
    {
        $tenantId = $this->tenantContext->getTenantId();
        if ($tenantId === null || !$this->authorization->hasPermission('organization.unit.view', $actor, $tenantId)) {
            return [
                'available' => false,
                'reason' => 'organization_unit_view_permission_required',
                'team_activity' => collect(),
                'department_activity' => collect(),
            ];
        }

        $fromUtc = Carbon::parse($from)->utc()->toDateTimeString();
        $toUtc = Carbon::parse($to)->utc()->toDateTimeString();
        $activity = DB::table('organization_audit_events as audit')
            ->join('organization_units as unit', function ($join): void {
                $join->on('unit.id', '=', 'audit.subject_id')
                    ->on('unit.tenant_id', '=', 'audit.tenant_id');
            })
            ->where('audit.tenant_id', $tenantId)
            ->where('audit.subject_type', 'unit')
            ->whereBetween('audit.created_at', [$fromUtc, $toUtc])
            ->orderByDesc('audit.created_at')
            ->limit(100)
            ->get([
                'audit.id',
                'audit.action',
                'audit.created_at',
                'unit.unit_type',
                'unit.code as unit_code',
                'unit.name_am as unit_name_am',
                'unit.name_en as unit_name_en',
            ]);

        $map = static fn ($item): array => [
            'id' => (string) $item->id,
            'action' => (string) $item->action,
            'unit_code' => (string) $item->unit_code,
            'unit_name_am' => $item->unit_name_am,
            'unit_name_en' => $item->unit_name_en,
            'created_at' => Carbon::parse($item->created_at)->toIso8601String(),
        ];

        return [
            'available' => true,
            'team_activity' => $activity->filter(fn ($item): bool => strtolower((string) $item->unit_type) === 'team')->map($map)->values(),
            'department_activity' => $activity->filter(fn ($item): bool => strtolower((string) $item->unit_type) === 'department')->map($map)->values(),
        ];
    }
}
