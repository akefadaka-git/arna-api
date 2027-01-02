<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\V2\Contracts;

use InvalidArgumentException;

final readonly class DashboardNodeSummary
{
    public function __construct(
        public DashboardNodeIdentity $identity,
        public string $labelKey,
        public string $localizedLabel,
        public string $lifecycleState,
        public bool $hasChildren,
    ) {
        if (trim($this->labelKey) === '' || strlen($this->labelKey) > 160 || trim($this->localizedLabel) === '' || strlen($this->localizedLabel) > 240) {
            throw new InvalidArgumentException('Dashboard node summary labels are required and bounded.');
        }

        if (! in_array($this->lifecycleState, DashboardNodeManifest::LIFECYCLE_STATES, true)) {
            throw new InvalidArgumentException('Dashboard node summary lifecycle state is unsupported.');
        }
    }

    public function toArray(): array
    {
        return [
            'node_id' => $this->identity->id,
            'node_type' => $this->identity->type,
            'parent_node_id' => $this->identity->parentId,
            'label_key' => $this->labelKey,
            'localized_label' => $this->localizedLabel,
            'lifecycle_state' => $this->lifecycleState,
            'has_children' => $this->hasChildren,
        ];
    }
}
