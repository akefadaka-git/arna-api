<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\V2\Contracts;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class DashboardCompositionWidgetResult
{
    public const STATUSES = ['ok', 'empty', 'partial', 'stale', 'unavailable', 'timeout', 'error', 'forbidden'];

    public function __construct(
        public string $widgetId,
        public string $providerKey,
        public string $providerContractVersion,
        public string $status,
        public DateTimeImmutable $generatedAt,
        public ?array $data,
        public ?DashboardLineage $lineage,
        public ?DashboardFreshness $freshness,
        public array $diagnostics,
    ) {
        foreach (['widget ID' => $this->widgetId, 'provider key' => $this->providerKey, 'provider contract version' => $this->providerContractVersion] as $name => $value) {
            if (trim($value) === '' || strlen($value) > 160) {
                throw new InvalidArgumentException('Composition result '.$name.' is required and bounded.');
            }
        }

        if (! in_array($this->status, self::STATUSES, true)) {
            throw new InvalidArgumentException('Unsupported v2 composition result status.');
        }

        if (array_diff(array_keys($this->diagnostics), ['correlation_id', 'error_code']) !== []) {
            throw new InvalidArgumentException('Composition diagnostics contain unsupported fields.');
        }

        if (! isset($this->diagnostics['correlation_id']) || ! is_string($this->diagnostics['correlation_id']) || strlen($this->diagnostics['correlation_id']) < 8 || strlen($this->diagnostics['correlation_id']) > 128) {
            throw new InvalidArgumentException('Composition diagnostics require an opaque correlation ID.');
        }

        if (isset($this->diagnostics['error_code']) && $this->diagnostics['error_code'] !== null && (! is_string($this->diagnostics['error_code']) || strlen($this->diagnostics['error_code']) > 80)) {
            throw new InvalidArgumentException('Composition diagnostics error code is invalid.');
        }

        if ($this->status === 'forbidden' && ($this->data !== null || $this->lineage !== null || $this->freshness !== null)) {
            throw new InvalidArgumentException('Forbidden results cannot disclose data, lineage or freshness.');
        }

        if ($this->status === 'stale' && ($this->freshness === null || ! $this->freshness->isStale)) {
            throw new InvalidArgumentException('Stale result status requires stale freshness evidence.');
        }

        if ($this->status === 'ok' && $this->freshness?->isStale === true) {
            throw new InvalidArgumentException('An ok result cannot carry stale freshness evidence.');
        }
    }

    public function toArray(): array
    {
        return [
            'widget_id' => $this->widgetId,
            'provider_key' => $this->providerKey,
            'provider_contract_version' => $this->providerContractVersion,
            'status' => $this->status,
            'generated_at' => $this->generatedAt->format(DATE_RFC3339),
            'data' => $this->data,
            'lineage' => $this->lineage?->toArray(),
            'freshness' => $this->freshness?->toArray(),
            'diagnostics' => $this->diagnostics,
        ];
    }
}
