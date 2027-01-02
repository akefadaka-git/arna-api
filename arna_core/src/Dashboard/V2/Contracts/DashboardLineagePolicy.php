<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\V2\Contracts;

use InvalidArgumentException;

final readonly class DashboardLineagePolicy
{
    public function __construct(public string $source, public string $calculationVersion, public ?string $sourceRevision = null)
    {
        if (trim($this->source) === '' || strlen($this->source) > 160 || trim($this->calculationVersion) === '' || strlen($this->calculationVersion) > 80) {
            throw new InvalidArgumentException('Widget lineage policy requires bounded source and calculation version values.');
        }

        if ($this->sourceRevision !== null && (trim($this->sourceRevision) === '' || strlen($this->sourceRevision) > 160)) {
            throw new InvalidArgumentException('Widget lineage source revision is invalid.');
        }
    }

    public function toArray(): array
    {
        return ['source' => $this->source, 'source_revision' => $this->sourceRevision, 'calculation_version' => $this->calculationVersion];
    }
}
