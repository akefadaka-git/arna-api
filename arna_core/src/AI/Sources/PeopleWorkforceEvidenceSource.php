<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\AI\\Sources;

use MaaleArna\\Arna\\Core\\AI\\Contracts\\DomainEvidenceSourceContract;
use MaaleArna\\Arna\\Core\\Domains\\People\\Services\\WorkforceAggregateProvider;

final class PeopleWorkforceEvidenceSource implements DomainEvidenceSourceContract
{
    public function __construct(
        private readonly WorkforceAggregateProvider $workforce,
    ) {
    }

    /**
     * Exposes only the People domain's active-workforce aggregate.
     *
     * @param array{tenant_id:int|string,actor_id:int|string} $scope
     * @param array<string,mixed> $query
     * @return iterable<array<string,mixed>>
     */
    public function retrieve(array $scope, array $query): iterable
    {
        if (($query['domain'] ?? null) !== 'people'
            || ($query['metric'] ?? null) !== 'active_workforce'
            || !isset($scope['tenant_id'], $scope['actor_id'])
            || !is_numeric($scope['tenant_id'])
            || !is_numeric($scope['actor_id'])
            || (int) $scope['tenant_id'] < 1
            || (int) $scope['actor_id'] < 1) {
            return [];
        }

        $tenantId = (int) $scope['tenant_id'];
        $observedAt = now()->toIso8601String();
        $activeCount = $this->workforce->activeEmployeeCount($tenantId);

        return [[
            'tenant_id' => $tenantId,
            'source_ref' => 'people://workforce/active',
            'evidence_id' => sprintf(
                'people.workforce.active:tenant-%d:%s',
                $tenantId,
                $observedAt
            ),
            'content' => sprintf(
                'Active workforce count: %d. Observed at %s.',
                $activeCount,
                $observedAt
            ),
            'domain' => 'people',
            'metric' => 'active_workforce',
            'observed_at' => $observedAt,
            'value' => ['active' => $activeCount],
        ]];
    }
}
