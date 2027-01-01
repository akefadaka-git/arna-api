<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Dashboard\\V2\\Validation;

use InvalidArgumentException;
use MaaleArna\\Arna\\Core\\Dashboard\\V2\\Catalogue\\DomainNodeCatalogueGuard;
use MaaleArna\\Arna\\Core\\Dashboard\\V2\\Contracts\\DashboardNodeIdentity;

final readonly class DashboardNodeGraphValidator
{
    private const ALLOWED_PARENTS = [
        'global' => [],
        'executive' => ['global'],
        'platform' => ['executive'],
        'application' => ['platform'],
        'domain' => ['application'],
        'department' => ['domain', 'application'],
        'functional' => ['domain', 'department', 'application'],
    ];

    public function __construct(
        private DomainNodeCatalogueGuard $domainCatalogueGuard,
        private int $maximumDepth = 6,
    ) {
        if ($this->maximumDepth < 1 || $this->maximumDepth > 6) {
            throw new InvalidArgumentException('Dashboard node depth must be between 1 and 6.');
        }
    }

    /** @param list<DashboardNodeIdentity> $nodes */
    public function assertValid(array $nodes): void
    {
        if ($nodes === []) {
            return;
        }

        $byId = [];
        foreach ($nodes as $node) {
            if (($node instanceof DashboardNodeIdentity) === false) {
                throw new InvalidArgumentException('Dashboard graph entries must be typed node identities.');
            }
            if (isset($byId[$node->id])) {
                throw new InvalidArgumentException('Dashboard node IDs must be unique.');
            }
            $byId[$node->id] = $node;
            $this->domainCatalogueGuard->assertResolvable($node);
        }

        $roots = array_filter($byId, static fn (DashboardNodeIdentity $node): bool => $node->parentId === null);
        if (count($roots) !== 1 || reset($roots)->type !== 'global') {
            throw new InvalidArgumentException('Dashboard graph must contain exactly one global root.');
        }

        foreach ($byId as $node) {
            if ($node->type === 'global') {
                if ($node->parentId !== null) {
                    throw new InvalidArgumentException('Global node must be the graph root.');
                }

                continue;
            }

            if ($node->parentId === null || isset($byId[$node->parentId]) === false) {
                throw new InvalidArgumentException('Dashboard node has a missing parent.');
            }

            $parent = $byId[$node->parentId];
            if (in_array($parent->type, self::ALLOWED_PARENTS[$node->type], true) === false) {
                throw new InvalidArgumentException('Dashboard node parent type is not permitted.');
            }

            if ($parent->type === 'global' && $node->type !== 'executive') {
                throw new InvalidArgumentException('Only the executive node may be a child of global.');
            }
        }

        foreach ($byId as $node) {
            $visited = [];
            $cursor = $node;
            $depth = 1;

            while ($cursor->parentId !== null) {
                if (isset($visited[$cursor->id])) {
                    throw new InvalidArgumentException('Dashboard node graph contains a cycle.');
                }
                $visited[$cursor->id] = true;
                $cursor = $byId[$cursor->parentId] ?? throw new InvalidArgumentException('Dashboard node graph contains an orphan.');
                $depth++;
                if ($depth > $this->maximumDepth) {
                    throw new InvalidArgumentException('Dashboard node graph exceeds maximum depth.');
                }
            }
        }
    }
}
