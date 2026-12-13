<?php
declare(strict_types=1);
namespace MaaleArna\Arna\Core\Dashboard\Security;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\ExecutiveOverviewAccessPolicy;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Exceptions\TenantException;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
class DashboardFamilyAccessPolicy {
    public function __construct(
        private readonly AuthorizationService $authorization,
        private readonly TenantContextService $tenantContext,
        private readonly ExecutiveOverviewAccessPolicy $executiveOverview,
    ) {}
    public function visibleWidgets(User $user, array $manifest, bool $strictTenant = false): array {
        $tenant = $this->tenantContext->getTenant();
        $resolvedTenantId = $tenant?->id !== null ? (int) $tenant->id : null;
        $tenantFailure = null;
        $visible = [];
        foreach ($manifest['widgets'] as $widget) {
            $scope = $widget['scope'];
            $widgetTenantId = null;
            if ($scope['tenant'] === 'required') {
                if ($resolvedTenantId === null) { $tenantFailure ??= TenantException::required(); continue; }
                $widgetTenantId = $resolvedTenantId;
                if (!$user->activeTenants()->where('tenants.id', $widgetTenantId)->exists()) {
                    $tenantFailure ??= TenantException::accessDenied();
                    continue;
                }
            }
            // Do not infer legal-entity or currency scope from client input.
            if ($scope['legal_entity'] === 'required' || $scope['currency'] === 'required') continue;
            if ($widget['permission'] === 'dashboard.executive.view') {
                $allowed = $widgetTenantId !== null && $this->executiveOverview->allows($user, $widgetTenantId);
            } else {
                $roles = $user->roles()->where('roles.is_active', true)->whereIn('roles.slug', $widget['audiences']);
                if ($widgetTenantId === null) $roles->whereNull('roles.tenant_id');
                else $roles->where('roles.tenant_id', $widgetTenantId);
                if (!$roles->exists()) continue;
                $permissionTenantId = $widgetTenantId ?? $resolvedTenantId;
                $allowed = $this->authorization->hasPermission($widget['permission'], $user, $permissionTenantId);
            }
            if ($allowed) $visible[] = ['definition' => $widget, 'tenant_id' => $widgetTenantId];
        }
        if ($strictTenant && $visible === [] && $tenantFailure !== null) throw $tenantFailure;
        return $visible;
    }
}