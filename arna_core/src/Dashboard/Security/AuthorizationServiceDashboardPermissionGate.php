<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Security;

use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardPermissionGate;

final class AuthorizationServiceDashboardPermissionGate implements DashboardPermissionGate
{
    public function __construct(private readonly AuthorizationService $authorization) {}

    public function hasTenantPermission(string $permission, User $user, int $tenantId): bool
    {
        return $this->authorization->hasPermission($permission, $user, $tenantId);
    }

    public function hasPlatformPermission(string $permission, User $user): bool
    {
        return $this->authorization->hasPlatformPermission($permission, $user);
    }
}
