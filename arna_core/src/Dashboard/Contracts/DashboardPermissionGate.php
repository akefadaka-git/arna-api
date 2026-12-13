<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Contracts;

use MaaleArna\Arna\Core\Auth\Models\User;

/** Authorization boundary used by the dashboard policy; keeps the policy testable. */
interface DashboardPermissionGate
{
    public function hasTenantPermission(string $permission, User $user, int $tenantId): bool;

    /** Checks only global grants; it must never fall back to the active tenant. */
    public function hasPlatformPermission(string $permission, User $user): bool;
}
