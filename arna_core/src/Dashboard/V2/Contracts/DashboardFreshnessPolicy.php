<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\V2\Contracts;

use InvalidArgumentException;

final readonly class DashboardFreshnessPolicy
{
    public function __construct(public int $maxAgeSeconds, public int $refreshHintSeconds, public ?string $sourceTimestampField = null)
    {
        if ($this->maxAgeSeconds < 0 || $this->maxAgeSeconds > 31536000 || $this->refreshHintSeconds < 0 || $this->refreshHintSeconds > 86400) {
            throw new InvalidArgumentException('Widget freshness policy values are outside their permitted bounds.');
        }

        if ($this->sourceTimestampField !== null && (trim($this->sourceTimestampField) === '' || strlen($this->sourceTimestampField) > 160)) {
            throw new InvalidArgumentException('Widget source timestamp field is invalid.');
        }
    }

    public function toArray(): array
    {
        return ['max_age_seconds' => $this->maxAgeSeconds, 'refresh_hint_seconds' => $this->refreshHintSeconds, 'source_timestamp_field' => $this->sourceTimestampField];
    }
}
