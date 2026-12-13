<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\AI\\Services;

use MaaleArna\\Arna\\Core\\AI\\Contracts\\ToolPermissionContract;
use MaaleArna\\Arna\\Core\\Auth\\Models\\User;
use MaaleArna\\Arna\\Core\\Authorization\\Services\\AuthorizationService;
use MaaleArna\\Arna\\Core\\Tenancy\\Services\\TenantContextService;

final class PeopleWorkforceToolPermission implements ToolPermissionContract
{
    private const TOOL = 'people.workforce.active.read';
    private const PERMISSION = 'people.workforce.view';

    public function __construct(
        private readonly AuthorizationService $authorization,
        private readonly TenantContextService $tenantContext,
    ) {
    }

    /** @param array<string,mixed> $scope */
    public function allows(string $tool, array $scope): bool
    {
        if ($tool !== self::TOOL
            || !isset($scope['tenant_id'], $scope['actor_id'])
            || !is_numeric($scope['tenant_id'])
            || !is_numeric($scope['actor_id'])) {
            return false;
        }

        $user = auth()->user();
        $tenantId = $this->tenantContext->getTenantId();
        $requestedTenantId = (int) $scope['tenant_id'];
        $actorId = (int) $scope['actor_id'];

        if (!$user instanceof User
            || !$user->is_active
            || (int) $user->getKey() !== $actorId
            || $requestedTenantId < 1
            || $tenantId === null
            || (string) $tenantId !== (string) $requestedTenantId
            || !$user->tenants()->whereKey($requestedTenantId)->exists()) {
            return false;
        }

        return $this->authorization->hasPermission(
            self::PERMISSION,
            $user,
            $requestedTenantId,
            'people'
        );
    }
}
