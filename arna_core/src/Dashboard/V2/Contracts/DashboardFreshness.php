<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\V2\Contracts;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class DashboardFreshness
{
    public function __construct(
        public int $maxAgeSeconds,
        public bool $isStale,
        public ?DateTimeImmutable $observedAt = null,
        public ?int $ageSeconds = null,
        public ?DateTimeImmutable $freshUntil = null,
    ) {
        if ($this->maxAgeSeconds < 0 || $this->maxAgeSeconds > 31536000 || ($this->ageSeconds !== null && $this->ageSeconds < 0)) {
            throw new InvalidArgumentException('Dashboard freshness age values are invalid.');
        }

        if ($this->isStale && ($this->observedAt === null || $this->ageSeconds === null || $this->ageSeconds <= $this->maxAgeSeconds)) {
            throw new InvalidArgumentException('Stale dashboard data requires an observed timestamp and age beyond its freshness limit.');
        }

        if (! $this->isStale && $this->ageSeconds !== null && $this->ageSeconds > $this->maxAgeSeconds) {
            throw new InvalidArgumentException('Fresh dashboard data cannot exceed its maximum age.');
        }
    }

    public function toArray(): array
    {
        return [
            'max_age_seconds' => $this->maxAgeSeconds,
            'observed_at' => $this->observedAt?->format(DATE_RFC3339),
            'is_stale' => $this->isStale,
            'age_seconds' => $this->ageSeconds,
            'fresh_until' => $this->freshUntil?->format(DATE_RFC3339),
        ];
    }
}
