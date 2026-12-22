<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Registry;

use InvalidArgumentException;
use MaaleArna\Arna\Core\Dashboard\Contracts\UniversalDashboardV2ContractValidator;

/** Immutable in-memory graph registry. Authorization is evaluated separately per request. */
final class UniversalDashboardV2NodeRegistry
{
    /** @var array<string, array<string,mixed>> */
    private array $nodes = [];

    public function __construct(array $envelopes, UniversalDashboardV2ContractValidator $validator)
    {
        if (!array_is_list($envelopes)) throw new InvalidArgumentException('Dashboard v2 registry must be a list.');
        foreach ($envelopes as $envelope) {
            if (!is_array($envelope)) throw new InvalidArgumentException('Every dashboard v2 envelope must be an object.');
            $valid = $validator->validate($envelope);
            $id = $valid['node']['node_id'];
            if (isset($this->nodes[$id])) throw new InvalidArgumentException('Dashboard node IDs must be unique.');
            $this->nodes[$id] = $valid;
        }
        $this->validateGraph();
        ksort($this->nodes, SORT_STRING);
    }

    public function all(): array { return array_values($this->nodes); }
    public function find(string $nodeId): ?array { return $this->nodes[$nodeId] ?? null; }

    public function childrenOf(string $nodeId): array
    {
        return array_values(array_filter($this->nodes, static fn (array $node): bool => $node['node']['parent_node_id'] === $nodeId));
    }

    private function validateGraph(): void
    {
        if ($this->nodes === []) return;
        if (!isset($this->nodes['global:main'])) throw new InvalidArgumentException('Dashboard graph requires global:main.');
        foreach ($this->nodes as $id => $envelope) {
            $node = $envelope['node'];
            $parentId = $node['parent_node_id'];
            if ($parentId === null) {
                if ($id !== 'global:main') throw new InvalidArgumentException('Only global:main may be a root node.');
                continue;
            }
            if (!isset($this->nodes[$parentId])) throw new InvalidArgumentException("Dashboard node $id has an unknown parent.");
            $parentType = $this->nodes[$parentId]['node']['node_type'];
            $allowed = match ($node['node_type']) {
                'executive' => ['global'],
                'platform' => ['executive'],
                'application' => ['platform'],
                'domain' => ['application'],
                'department' => ['application', 'domain'],
                'functional' => ['domain', 'department'],\n                'audience_view' => ['executive'],
                default => [],
            };
            if (!in_array($parentType, $allowed, true)) throw new InvalidArgumentException("Dashboard node $id has an invalid parent type.");
            $seen = [$id => true];
            $cursor = $parentId;
            while ($cursor !== null) {
                if (isset($seen[$cursor])) throw new InvalidArgumentException('Dashboard node graph contains a cycle.');
                $seen[$cursor] = true;
                $cursor = $this->nodes[$cursor]['node']['parent_node_id'];
            }
            if (in_array($node['node_type'], ['domain', 'department', 'functional'], true)) {
                $applicationAncestorId = $parentId;
                while ($this->nodes[$applicationAncestorId]['node']['node_type'] !== 'application') {
                    $applicationAncestorId = $this->nodes[$applicationAncestorId]['node']['parent_node_id'];
                    if ($applicationAncestorId === null) throw new InvalidArgumentException("Dashboard node $id has no owning application.");
                }
                $application = $this->nodes[$applicationAncestorId]['node'];
                if (($node['application_id'] ?? null) !== $application['application_id'] ||
                    ($node['application_slug'] ?? null) !== $application['application_slug']) {
                    throw new InvalidArgumentException("Dashboard node $id does not match its owning application.");
                }
            }
        }
    }
}
