<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Domains\\Organization\\Services;

use MaaleArna\\Arna\\Core\\Auth\\Models\\User;
use MaaleArna\\Arna\\Core\\Authorization\\Services\\AuthorizationService;
use MaaleArna\\Arna\\Core\\Domains\\Organization\\Models\\OrganizationProject;
use MaaleArna\\Arna\\Core\\Domains\\Organization\\Models\\OrganizationProjectMember;

final class OrganizationProjectAuthorizationService
{
    private const PROJECT_PERMISSIONS = [
        'project.view',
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

        $personId = \\MaaleArna\\Arna\\Core\\Domains\\People\\Models\\Person::query()->where('user_id', $user->getAuthIdentifier())->value('id');
        if (!$personId) {
            return false;
        }

        if ((int) $project->manager_person_id === (int) $personId || (int) $project->coordinator_person_id === (int) $personId) {\n            return $permission === 'project.view' || $permission === 'project.task.view' || $permission === 'project.milestone.view' || $permission === 'project.document.view' || $permission === 'project.risk.view';\n        }\n\n        return OrganizationProjectMember::query()
            ->where('tenant_id', $project->tenant_id)
            ->where('project_id', $project->id)
            ->where('person_id', $personId)
            ->where('status', 'active')
            ->whereDate('starts_on', '<=', now()->toDateString())
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', now()->toDateString()))
            ->get()
            ->contains(fn (OrganizationProjectMember $member): bool => in_array($permission, $member->permission_slugs ?? [], true));
    }

    public function assertAllowed(User $user, OrganizationProject $project, string $permission): void
    {
        abort_unless($this->allows($user, $project, $permission), 403, 'The requested project-scoped permission is not assigned.');
    }
}
