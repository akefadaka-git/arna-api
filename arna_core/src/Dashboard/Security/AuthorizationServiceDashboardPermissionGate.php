<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Security;

use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\ExecutiveOverviewAccessPolicy;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardPermissionGate;

final class AuthorizationServiceDashboardPermissionGate implements DashboardPermissionGate
{
    public function __construct(
        private readonly AuthorizationService $authorization,
        private readonly ExecutiveOverviewAccessPolicy $executiveOverview,
    ) {}

    public function hasFamilyEntryPermission(string $permission, array $audiences, User $user, int $tenantId): bool
    {
        // The manifest may further restrict the frozen audience; never widen it.
        $audience = $user->roles()
            ->where('roles.is_active', true)
            ->where('roles.tenant_id', $tenantId)
            ->whereIn('roles.slug', $audiences)
            ->exists();

        if (!$audience) {
            return false;
        }

        if ($permission === 'dashboard.executive.view') {
            // Preserve the frozen CEO/President/Finance Manager audience policy.
            return $this->executiveOverview->allows($user, $tenantId);
        }

        return $this->authorization->hasTenantScopedPermission($permission, $user, $tenantId);
    }

    public function hasTenantWidgetPermission(string $permission, array $audiences, User $user, int $tenantId): bool
    {
        $audience = $user->roles()
            ->where('roles.is_active', true)
            ->where('roles.tenant_id', $tenantId)
            ->whereIn('roles.slug', $audiences)
            ->exists();

        return $audience && $this->authorization->hasTenantScopedPermission($permission, $user, $tenantId);
    }

    public function hasPlatformWidgetPermission(string $permission, array $audiences, User $user): bool
    {
        $audience = $user->roles()
            ->where('roles.is_active', true)
            ->whereNull('roles.tenant_id')
            ->whereIn('roles.slug', $audiences)
            ->exists();

        return $audience && $this->authorization->hasPlatformPermission($permission, $user);
    }
}
