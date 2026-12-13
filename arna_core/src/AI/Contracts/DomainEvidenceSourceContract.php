<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\AI\Contracts;

interface DomainEvidenceSourceContract
{
    /**
     * @param array{tenant_id:int|string,actor_id:int|string} $scope
     * @param array<string,mixed> $query
     * @return iterable<array<string,mixed>>
     */
    public function retrieve(array $scope, array $query): iterable;
}
