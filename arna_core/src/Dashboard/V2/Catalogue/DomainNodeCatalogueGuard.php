<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\V2\Catalogue;

use MaaleArna\Arna\Core\Dashboard\V2\Contracts\DashboardNodeIdentity;
use UnexpectedValueException;

final readonly class DomainNodeCatalogueGuard
{
    public function __construct(
        private VersionedDomainCatalogue $catalogue,
    ) {
    }

    public function assertResolvable(DashboardNodeIdentity $node): void
    {
        if ($node->type !== 'domain') {
            return;
        }

        $catalogueId = $node->domainCatalogueId;
        $catalogueVersion = $node->domainCatalogueVersion;
        $ownerDomainKey = $node->ownerDomainKey;

        if (
            $catalogueId === null || trim($catalogueId) === ''
            || $catalogueVersion === null || trim($catalogueVersion) === ''
            || $ownerDomainKey === null || trim($ownerDomainKey) === ''
        ) {
            throw new UnexpectedValueException('Domain node has incomplete catalogue identity.');
        }

        if ($node->id !== 'domain:'.$ownerDomainKey) {
            throw new UnexpectedValueException('Domain node ID must match its stable canonical owner key.');
        }

        try {
            $resolved = $this->catalogue->contains($catalogueId, $catalogueVersion, $ownerDomainKey);
        } catch (\Throwable) {
            throw new UnexpectedValueException('Domain catalogue resolution failed closed.');
        }

        if ($resolved === false) {
            throw new UnexpectedValueException('Domain node does not resolve in the approved catalogue version.');
        }
    }
}
