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

    public function view(User $user): bool
    {
        return $this->authorization->hasPermission('platform.applications.read', $user);
    }

    public function manage(User $user): bool
    {
        return $this->authorization->hasPermission('platform.applications.manage', $user);
    }

    public function manageAssignments(User $user): bool
    {
        return $this->manage($user);
    }

    public function manageOverrides(User $user): bool
    {
        return $this->manage($user);
    }
}
