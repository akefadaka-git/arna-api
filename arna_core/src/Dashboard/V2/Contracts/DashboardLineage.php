<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\V2\Contracts;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class DashboardLineage
{
    public function __construct(
        public string $source,
        public string $calculationVersion,
        public ?string $sourceRevision = null,
        public ?string $watermark = null,
        public ?DateTimeImmutable $observedAt = null,
        public ?DateTimeImmutable $coverageStart = null,
        public ?DateTimeImmutable $coverageEnd = null,
    ) {
        if (trim($this->source) === '' || strlen($this->source) > 160 || trim($this->calculationVersion) === '' || strlen($this->calculationVersion) > 80) {
            throw new InvalidArgumentException('Dashboard lineage requires bounded source and calculation version values.');
        }

        if ($this->sourceRevision !== null && strlen($this->sourceRevision) > 160) {
            throw new InvalidArgumentException('Dashboard lineage source revision is too long.');
        }

        if ($this->watermark !== null && strlen($this->watermark) > 160) {
            throw new InvalidArgumentException('Dashboard lineage watermark is too long.');
        }

        if ($this->coverageStart !== null && $this->coverageEnd !== null && $this->coverageStart > $this->coverageEnd) {
            throw new InvalidArgumentException('Dashboard lineage coverage interval is reversed.');
        }
    }

    public function toArray(): array
    {
        return [
            'source' => $this->source,
            'source_revision' => $this->sourceRevision,
            'watermark' => $this->watermark,
            'calculation_version' => $this->calculationVersion,
            'observed_at' => $this->observedAt?->format(DATE_RFC3339),
            'coverage_start' => $this->coverageStart?->format(DATE_RFC3339),
            'coverage_end' => $this->coverageEnd?->format(DATE_RFC3339),
        ];
    }
}
