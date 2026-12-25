<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\V2\Catalogue;

/**
 * Read-only port to the owner-approved, immutable domain catalogue.
 */
interface VersionedDomainCatalogue
{
    public function contains(
        string $catalogueId,
        string $catalogueVersion,
        string $ownerDomainKey,
    ): bool;
}
