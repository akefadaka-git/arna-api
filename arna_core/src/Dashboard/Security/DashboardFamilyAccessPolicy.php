<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Security;

use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardPermissionGate;
use MaaleArna\Arna\Core\Exceptions\TenantException;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;

final class DashboardFamilyAccessPolicy
{
    public function __construct(
        private readonly DashboardPermissionGate $permissions,
        private readonly TenantContextService $tenantContext,
    ) {}

    public function visibleWidgets(User $user, array $manifest, bool $strictTenant = false): array
    {
        $tenant = $this->tenantContext->getTenant();
        $tenantId = $tenant?->id !== null ? (int) $tenant->id : null;
        if ($tenantId === null) {
            if ($strictTenant) throw TenantException::required();
            return [];
        }

        // Membership is a prerequisite for the tenant-bound family entry gate.
        if (!$user->activeTenants()->where('tenants.id', $tenantId)->exists()) {
            if ($strictTenant) throw TenantException::accessDenied();
            return [];
        }

        // Gate 1: the family entry permission and approved family audience.
        if (!$this->permissions->hasFamilyEntryPermission(
            $manifest['entry_permission'],
            $manifest['audiences'],
            $user,
            $tenantId,
        )) {
            return [];
        }

        // Gate 2: each widget's own source-domain permission and scope.
        $visible = [];
        foreach ($manifest['widgets'] as $widget) {
            $scope = $widget['scope'];
            if ($scope['legal_entity'] === 'required' || $scope['currency'] === 'required') {
                // Until trusted server-side entity/currency resolvers exist, fail closed.
                continue;
            }

            if ($scope['tenant'] === 'required') {
                $allowed = $this->permissions->hasTenantWidgetPermission(
                    $widget['permission'],
                    $widget['audiences'],
                    $user,
                    $tenantId,
                );
                $widgetTenantId = $tenantId;
            } else {
                // Global permission evaluation cannot fall back to the active tenant.
                $allowed = $this->permissions->hasPlatformWidgetPermission(
                    $widget['permission'],
                    $widget['audiences'],
                    $user,
                );
                $widgetTenantId = null;
            }

            if ($allowed) {
                $visible[] = ['definition' => $widget, 'tenant_id' => $widgetTenantId];
            }
        }

        return $visible;
    }
}
