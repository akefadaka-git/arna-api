<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\V2\Validation;

use InvalidArgumentException;
use MaaleArna\Arna\Core\Dashboard\V2\Contracts\DashboardNodeManifest;

final class DashboardManifestValidator
{
    public function assertValid(DashboardNodeManifest $manifest): void
    {
        $identity = $manifest->identity;
        if ($identity->type === 'domain') {
            if ($identity->domainCatalogueId === null || $identity->domainCatalogueVersion === null || $identity->ownerDomainKey === null) {
                throw new InvalidArgumentException('Domain manifest requires versioned catalogue metadata.');
            }
        } elseif ($identity->domainCatalogueId !== null || $identity->domainCatalogueVersion !== null || $identity->ownerDomainKey !== null) {
            throw new InvalidArgumentException('Non-domain manifest cannot contain domain catalogue metadata.');
        }
    }
}
