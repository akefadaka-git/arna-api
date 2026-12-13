<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\AI\Services;

use MaaleArna\Arna\Core\AI\Contracts\DomainEvidenceSourceContract;

final class UnavailableDomainEvidenceSource implements DomainEvidenceSourceContract
{
    public function retrieve(array $scope, array $query): iterable
    {
        return [];
    }
}
