<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Authorization\Policies;

use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Authorization\Services\AuthorizationService;

/** Policy for central access-control administration operations. */
final class AccessControlPolicy
{
    public function __construct(private readonly AuthorizationService $authorization)
    {
    }

    public function view(User $user, string $permission = 'platform.access.read'): bool
    {
        return $this->authorization->hasPermission($permission, $user);
    }

    public function manage(User $user, string $permission = 'platform.access.manage'): bool
    {
        return $this->authorization->hasPermission($permission, $user);
    }

    public function manageAssignments(User $user): bool
    {
        return $this->manage($user, 'platform.access.assignments.manage');
    }

    public function manageOverrides(User $user): bool
    {
        return $this->manage($user, 'platform.access.overrides.manage');
    }
}
