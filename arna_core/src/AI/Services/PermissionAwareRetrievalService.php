<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\AI\Services;

use InvalidArgumentException;
use MaaleArna\Arna\Core\AI\Contracts\DomainEvidenceSourceContract;
use MaaleArna\Arna\Core\AI\Contracts\ToolPermissionContract;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class PermissionAwareRetrievalService
{
    public function __construct(
        private readonly DomainEvidenceSourceContract $source,
        private readonly ToolPermissionContract $permissions,
    ) {
    }

    /**
     * @param array<string,mixed> $scope
     * @param array<string,mixed> $query
     * @return list<array<string,mixed>>
     */
    public function retrieve(string $tool, array $scope, array $query): array
    {
        if (!isset($scope['tenant_id'], $scope['actor_id'])
            || !is_numeric($scope['tenant_id'])
            || !is_numeric($scope['actor_id'])) {
            throw new InvalidArgumentException('Tenant and actor scope are required for AI retrieval.');
        }

        if (!$this->permissions->allows($tool, $scope)) {
            throw new AccessDeniedHttpException('The actor is not authorized for this AI retrieval tool.');
        }

        $tenantId = (int) $scope['tenant_id'];
        $evidence = [];

        foreach ($this->source->retrieve($scope, $query) as $item) {
            if (!is_array($item)
                || !isset($item['tenant_id'], $item['source_ref'], $item['evidence_id'], $item['content'])
                || (int) $item['tenant_id'] !== $tenantId
                || !is_string($item['source_ref'])
                || $item['source_ref'] === ''
                || !is_string($item['evidence_id'])
                || $item['evidence_id'] === '') {
                continue;
            }

            $evidence[] = $item;
        }

        return $evidence;
    }
}
