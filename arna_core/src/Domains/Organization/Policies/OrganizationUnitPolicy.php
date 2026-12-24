<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Domains\\Organization\\Policies;

use MaaleArna\\Arna\\Core\\Auth\\Models\\User;
use MaaleArna\\Arna\\Core\\Authorization\\Services\\AuthorizationService;
use MaaleArna\\Arna\\Core\\Domains\\Organization\\Models\\OrganizationAssignment;
use MaaleArna\\Arna\\Core\\Domains\\Organization\\Models\\OrganizationUnit;
use MaaleArna\\Arna\\Core\\Domains\\People\\Models\\Person;
use MaaleArna\\Arna\\Core\\Domains\\People\\Models\\PersonTenantAccess;

final class OrganizationUnitPolicy
{
    public function __construct(private readonly AuthorizationService $authorization)
    {
    }

    public function viewAny(User $user): bool
    {
        $tenantId = $this->tenantId();
        if ($tenantId === null || !$this->allows($user, 'organization.unit.view', $tenantId)) {
            return false;
        }

        return !$this->isDepartmentHead($user, $tenantId)
            || $this->visibleUnitIds($user, $tenantId) !== [];
    }

    public function view(User $user, OrganizationUnit $unit): bool
    {
        $tenantId = $this->tenantId();
        if ($tenantId === null || (int) $unit->tenant_id !== $tenantId
            || !$this->allows($user, 'organization.unit.view', $tenantId)) {
            return false;
        }

        if (!$this->isDepartmentHead($user, $tenantId)) {
            return true;
        }

        return in_array((int) $unit->id, $this->visibleUnitIds($user, $tenantId), true);
    }

    public function create(User $user): bool
    {
        $tenantId = $this->tenantId();

        return $tenantId !== null
            && !$this->isDepartmentHead($user, $tenantId)
            && $this->allows($user, 'organization.unit.manage', $tenantId);
    }

    public function update(User $user, OrganizationUnit $unit): bool
    {
        $tenantId = $this->tenantId();

        return $tenantId !== null
            && (int) $unit->tenant_id === $tenantId
            && !$this->isDepartmentHead($user, $tenantId)
            && $this->allows($user, 'organization.unit.manage', $tenantId);
    }

    public function delete(User $user, OrganizationUnit $unit): bool
    {
        return $this->update($user, $unit);
    }

    /**
     * Null means an unrestricted tenant administrator; an array is the
     * Department Head's actively assigned unit tree (possibly empty).
     *
     * @return list<int>|null
     */
    public function visibleUnitIds(User $user, ?int $tenantId = null): ?array
    {
        $tenantId ??= $this->tenantId();
        if ($tenantId === null) {
            return [];
        }
        if (!$this->isDepartmentHead($user, $tenantId)) {
            return null;
        }

        $person = Person::query()
            ->where('user_id', $user->getKey())
            ->where('status', 'active')
            ->whereNull('deleted_at')
            ->whereHas('tenantAccesses', fn ($q) => $q
                ->where('tenant_id', $tenantId)
                ->where('status', 'active'))
            ->first();

        if (!$person || !$user->is_active) {
            return [];
        }

        $today = now()->toDateString();
        $visible = OrganizationAssignment::query()
            ->where('tenant_id', $tenantId)
            ->where('person_id', $person->getKey())
            ->where('status', 'active')
            ->whereDate('starts_on', '<=', $today)
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today))
            ->whereHas('unit', fn ($q) => $q->where('tenant_id', $tenantId)->where('status', 'active'))
            ->pluck('organization_unit_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        // Include active descendants, but never cross the resolved tenant.
        $frontier = $visible;
        for ($depth = 0; $frontier !== [] && $depth < 100; $depth++) {
            $children = OrganizationUnit::query()
                ->where('tenant_id', $tenantId)
                ->where('status', 'active')
                ->whereIn('parent_id', $frontier)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $new = array_values(array_diff($children, $visible));
            if ($new === []) {
                break;
            }
            $visible = array_values(array_unique([...$visible, ...$new]));
            $frontier = $new;
        }

        sort($visible);

        return $visible;
    }

    private function isDepartmentHead(User $user, int $tenantId): bool
    {
        return $user->hasRole('department_head', $tenantId);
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
