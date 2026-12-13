<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Contracts;

use MaaleArna\Arna\Core\Auth\Models\User;

interface DashboardPermissionGate
{
    public function hasFamilyEntryPermission(string $permission, array $audiences, User $user, int $tenantId): bool;
    public function hasTenantWidgetPermission(string $permission, array $audiences, User $user, int $tenantId): bool;
    public function hasPlatformWidgetPermission(string $permission, array $audiences, User $user): bool;
}
