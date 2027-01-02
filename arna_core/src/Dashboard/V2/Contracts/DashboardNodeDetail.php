<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\V2\Contracts;

use InvalidArgumentException;

final readonly class DashboardNodeDetail
{
    /** @param list<DashboardNodeSummary> $children */
    public function __construct(
        public DashboardNodeManifest $node,
        public array $children,
        public string $registryRevision,
        public DashboardEffectiveContext $effectiveContext,
    ) {
        if (trim($this->registryRevision) === '' || strlen($this->registryRevision) > 160) {
            throw new InvalidArgumentException('Dashboard registry revision is required and bounded.');
        }

        if ($this->effectiveContext->nodeId !== null && $this->effectiveContext->nodeId !== $this->node->identity->id) {
            throw new InvalidArgumentException('Dashboard detail context must match the requested node.');
        }

        $seen = [];
        foreach ($this->children as $child) {
            if (! $child instanceof DashboardNodeSummary || isset($seen[$child->identity->id])) {
                throw new InvalidArgumentException('Dashboard detail children must be typed and unique.');
            }
            $seen[$child->identity->id] = true;
        }
    }
}
