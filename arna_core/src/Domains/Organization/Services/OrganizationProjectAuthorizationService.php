<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Organization\Services;

use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;
use MaaleArna\Arna\Core\Domains\Organization\Models\OrganizationProject;
use MaaleArna\Arna\Core\Domains\Organization\Models\OrganizationProjectMember;

final class OrganizationProjectAuthorizationService
{
    private const PROJECT_PERMISSIONS = [
        'project.view', 'project.team.view', 'project.member.assign',
        'project.task.view', 'project.task.create', 'project.task.update', 'project.task.assign',
        'project.milestone.view', 'project.milestone.manage',
        'project.document.view', 'project.document.upload',
        'project.risk.view', 'project.risk.manage',
        'project.budget.view', 'project.cost.record',
    ];

    public function __construct(private readonly AuthorizationService $authorization)
    {
    }

    /** @return list<string> */
    public static function assignablePermissions(): array
    {
        return self::PROJECT_PERMISSIONS;
    }

    public function allows(User $user, OrganizationProject $project, string $permission): bool
    {
        if ((int) $project->tenant_id !== (int) arna_tenant_id() || !in_array($permission, self::PROJECT_PERMISSIONS, true)) {
            return false;
        }

        if ($this->authorization->hasPermission('organization.project.manage', $user, (int) $project->tenant_id)) {
            return true;
        }

        $personId = \MaaleArna\Arna\Core\Domains\People\Models\Person::query()->where('user_id', $user->getAuthIdentifier())->value('id');
        if (!$personId) {
            return false;
        }

        $scopeUnitIds = [];
        $currentUnitId = (int) $project->owning_department_id;
        $visited = [];
        while ($currentUnitId > 0 && !in_array($currentUnitId, $visited, true)) {
            $visited[] = $currentUnitId;
            $unit = \MaaleArna\Arna\Core\Domains\Organization\Models\OrganizationUnit::query()
                ->where('tenant_id', $project->tenant_id)->find($currentUnitId);
            if (!$unit) {
                break;
            }
            $scopeUnitIds[] = (int) $unit->id;
            $currentUnitId = (int) ($unit->parent_id ?? 0);
        }
        $departmentAssignments = \MaaleArna\Arna\Core\Domains\Organization\Models\OrganizationAssignment::query()
            ->where('tenant_id', $project->tenant_id)
            ->whereIn('organization_unit_id', $scopeUnitIds)
            ->where('person_id', $personId)
            ->whereIn('status', ['active', 'scheduled'])
            ->whereDate('starts_on', '<=', now()->toDateString())
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', now()->toDateString()))
            ->whereHas('unit', fn ($q) => $q->where('status', 'active'))
            ->get();

        if ($departmentAssignments->contains(
            fn ($assignment): bool => in_array('organization.project.manage', $assignment->permission_slugs ?? [], true)
        )) {
            return true;
        }
        if ($permission === 'project.member.assign' && $departmentAssignments->contains(
            fn ($assignment): bool => in_array('organization.project.member.assign', $assignment->permission_slugs ?? [], true)
        )) {
            return true;
        }
        if ($permission === 'project.team.view' && $departmentAssignments->contains(
            fn ($assignment): bool => in_array('organization.project.member.assign', $assignment->permission_slugs ?? [], true)
        )) {
            return true;
        }
        if (in_array($permission, ['project.view', 'project.task.view', 'project.milestone.view', 'project.document.view', 'project.risk.view'], true)
            && $departmentAssignments->contains(
                fn ($assignment): bool => in_array('organization.project.view', $assignment->permission_slugs ?? [], true)
            )) {
            return true;
        }

        return OrganizationProjectMember::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->where('person_id', $personId)
            ->whereIn('status', ['active', 'scheduled'])
            ->whereDate('starts_on', '<=', now()->toDateString())
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', now()->toDateString()))
            ->get()
            ->contains(fn (OrganizationProjectMember $member): bool => in_array($permission, $member->permission_slugs ?? [], true));
    }


    /** @return list<string> */
    public function assignablePermissionsFor(User $user, OrganizationProject $project): array
    {
        if ((int) $project->tenant_id !== (int) arna_tenant_id()) {
            return [];
        }
        if ($this->authorization->hasPermission('organization.project.manage', $user, (int) $project->tenant_id)) {
            return self::PROJECT_PERMISSIONS;
        }

        $personId = \MaaleArna\Arna\Core\Domains\People\Models\Person::query()
            ->where('user_id', $user->getAuthIdentifier())->value('id');
        if (!$personId) {
            return [];
        }

        $scopeIds = [];
        $currentId = (int) $project->owning_department_id;
        $visited = [];
        while ($currentId > 0 && !in_array($currentId, $visited, true)) {
            $visited[] = $currentId;
            $unit = \MaaleArna\Arna\Core\Domains\Organization\Models\OrganizationUnit::query()
                ->where('tenant_id', $project->tenant_id)->find($currentId);
            if (!$unit) {
                break;
            }
            $scopeIds[] = (int) $unit->id;
            $currentId = (int) ($unit->parent_id ?? 0);
        }

        $assignments = \MaaleArna\Arna\Core\Domains\Organization\Models\OrganizationAssignment::query()
            ->where('tenant_id', $project->tenant_id)->whereIn('organization_unit_id', $scopeIds)
            ->where('person_id', $personId)->whereIn('status', ['active', 'scheduled'])
            ->whereDate('starts_on', '<=', now()->toDateString())
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', now()->toDateString()))
            ->whereHas('unit', fn ($q) => $q->where('status', 'active'))->get();

        if ($assignments->contains(fn ($assignment): bool =>
            in_array('organization.project.manage', $assignment->permission_slugs ?? [], true)
        )) {
            return self::PROJECT_PERMISSIONS;
        }

        $allowed = [];
        if ($assignments->contains(fn ($assignment): bool =>
            in_array('organization.project.member.assign', $assignment->permission_slugs ?? [], true)
        )) {
            $allowed = array_merge($allowed, ['project.view', 'project.team.view', 'project.member.assign']);
        }

        $memberships = OrganizationProjectMember::query()->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)->where('person_id', $personId)
            ->whereIn('status', ['active', 'scheduled'])
            ->whereDate('starts_on', '<=', now()->toDateString())
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', now()->toDateString()))
            ->get();
        foreach ($memberships as $membership) {
            if (in_array('project.member.assign', $membership->permission_slugs ?? [], true)) {
                $allowed = array_merge($allowed, $membership->permission_slugs ?? []);
            }
        }

        return array_values(array_unique(array_intersect(self::PROJECT_PERMISSIONS, $allowed)));
    }

    public function assertAllowed(User $user, OrganizationProject $project, string $permission): void
    {
        abort_unless($this->allows($user, $project, $permission), 403, 'The requested project-scoped permission is not assigned.');
    }
}
