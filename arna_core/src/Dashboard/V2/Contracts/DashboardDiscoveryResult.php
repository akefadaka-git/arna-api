<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\V2\Contracts;

use InvalidArgumentException;

final readonly class DashboardDiscoveryResult
{
    /** @param list<DashboardNodeSummary> $nodes */
    public function __construct(public array $nodes, public string $registryRevision, public ?string $nextCursor = null)
    {
        if (trim($this->registryRevision) === '' || strlen($this->registryRevision) > 160 || count($this->nodes) > 50) {
            throw new InvalidArgumentException('Dashboard discovery revision or page size is invalid.');
        }

        if ($this->nextCursor !== null && (trim($this->nextCursor) === '' || strlen($this->nextCursor) > 512)) {
            throw new InvalidArgumentException('Dashboard discovery cursor is invalid.');
        }

        $seen = [];
        foreach ($this->nodes as $node) {
            if (! $node instanceof DashboardNodeSummary || isset($seen[$node->identity->id])) {
                throw new InvalidArgumentException('Dashboard discovery nodes must be typed and unique.');
            }
            $seen[$node->identity->id] = true;
        }
    }

    public function toArray(): array
    {
        return [
            'nodes' => array_map(static fn (DashboardNodeSummary $node): array => $node->toArray(), $this->nodes),
            'registry_revision' => $this->registryRevision,
            'next_cursor' => $this->nextCursor,
        ];
    }
}
