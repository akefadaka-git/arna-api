<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Domains\\Organization\\Policies;

use MaaleArna\\Arna\\Core\\Auth\\Models\\User;
use MaaleArna\\Arna\\Core\\Authorization\\Services\\AuthorizationService;
use MaaleArna\\Arna\\Core\\Domains\\Organization\\Models\\OrganizationAssignment;

final class OrganizationAssignmentPolicy
{
    public function __construct(
        private readonly AuthorizationService $authorization,
        private readonly OrganizationUnitPolicy $units,
    ) {
    }

    public function viewAny(User $user): bool
    {
        $tenantId = $this->tenantId();
        if ($tenantId === null || !$this->allows($user, 'organization.assignment.view', $tenantId)) {
            return false;
        }

        return !$user->hasRole('department_head', $tenantId)
            || $this->units->visibleUnitIds($user, $tenantId) !== [];
    }

    public function view(User $user, OrganizationAssignment $assignment): bool
    {
        $tenantId = $this->tenantId();
        if ($tenantId === null || (int) $assignment->tenant_id !== $tenantId
            || !$this->allows($user, 'organization.assignment.view', $tenantId)) {
            return false;
        }

        $unitIds = $this->units->visibleUnitIds($user, $tenantId);

        return $unitIds === null
            || in_array((int) $assignment->organization_unit_id, $unitIds, true);
    }

    public function create(User $user): bool
    {
        $tenantId = $this->tenantId();

        return $tenantId !== null
            && !$user->hasRole('department_head', $tenantId)
            && $this->allows($user, 'organization.assignment.manage', $tenantId);
    }

    public function update(User $user, int $tenantId): bool
    {
        $resolvedTenant = $this->tenantId();

        return $resolvedTenant !== null
            && $resolvedTenant === $tenantId
            && !$user->hasRole('department_head', $tenantId)
            && $this->allows($user, 'organization.assignment.manage', $tenantId);
    }

    private function allows(User $user, string $permission, int $tenantId): bool
    {
        return $this->authorization->hasPermission($permission, $user, $tenantId);
    }

    private function tenantId(): ?int
    {
        if (!function_exists('arna_tenant_id') || arna_tenant_id() === null) {
            return null;
        }

        return (int) arna_tenant_id();
    }
}
