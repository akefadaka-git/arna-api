<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\V2\Contracts;

use InvalidArgumentException;
use JsonException;

final readonly class DashboardCompositionRequest
{
    private const AUTHORITY_FILTER_KEYS = [
        'application', 'application_id', 'tenant', 'tenant_id', 'legal_entity',
        'legal_entity_id', 'domain', 'domain_id', 'resource', 'resource_id',
        'scope', 'principal', 'principal_id', 'user_id', 'actor_id',
    ];

    public function __construct(public array $widgetIds, public array $filters, public string $clientContextVersion)
    {
        if ($this->widgetIds === [] || count($this->widgetIds) > 12 || count(array_unique($this->widgetIds)) !== count($this->widgetIds)) {
            throw new InvalidArgumentException('Composition requests require one to twelve unique widget IDs.');
        }

        foreach ($this->widgetIds as $widgetId) {
            if (! is_string($widgetId) || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]*$/', $widgetId)) {
                throw new InvalidArgumentException('Composition widget IDs must be stable identifiers.');
            }
        }

        if (trim($this->clientContextVersion) === '' || strlen($this->clientContextVersion) > 128 || count($this->filters) > 40) {
            throw new InvalidArgumentException('Composition request context version or filter count is invalid.');
        }

        if ($this->filters !== [] && array_is_list($this->filters)) {
            throw new InvalidArgumentException('Composition filters must be an object-shaped map.');
        }

        $this->assertSafeFilterValues($this->filters);

        try {
            $encoded = json_encode($this->filters, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('Composition filters must contain JSON-compatible values.');
        }

        if (strlen($encoded) > 8192) {
            throw new InvalidArgumentException('Composition filters exceed the request size budget.');
        }
    }

    private function assertSafeFilterValues(array $filters): void
    {
        foreach ($filters as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::AUTHORITY_FILTER_KEYS, true)) {
                throw new InvalidArgumentException('Composition filters cannot supply authorization or scope selectors.');
            }

            if (is_array($value)) {
                $this->assertSafeFilterValues($value);
            } elseif (! is_scalar($value) && $value !== null) {
                throw new InvalidArgumentException('Composition filters must contain scalar or nested array values.');
            }
        }
    }

    public function toArray(): array
    {
        return ['widget_ids' => $this->widgetIds, 'filters' => $this->filters, 'client_context_version' => $this->clientContextVersion];
    }
}
