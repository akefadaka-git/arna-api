<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\V2\Contracts;

use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;

final readonly class DashboardPublicProjection
{
    public function __construct(public string $projectionKey, public string $publicationRevision, public DateTimeImmutable $publishedAt, public array $data)
    {
        if (! preg_match('/^[a-z0-9][a-z0-9._-]*$/', $this->projectionKey) || strlen($this->projectionKey) > 120) {
            throw new InvalidArgumentException('Public projection key must be a stable allowlisted identifier.');
        }

        if (trim($this->publicationRevision) === '' || strlen($this->publicationRevision) > 160) {
            throw new InvalidArgumentException('Public projection revision is required and bounded.');
        }

        try {
            $encoded = json_encode($this->data, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('Public projection data must be JSON-compatible.');
        }

        if (strlen($encoded) > 131072) {
            throw new InvalidArgumentException('Public projection exceeds the response size budget.');
        }
    }

    public function toArray(): array
    {
        return [
            'schema_version' => DashboardResponseEnvelope::SCHEMA_VERSION,
            'projection_key' => $this->projectionKey,
            'publication_revision' => $this->publicationRevision,
            'published_at' => $this->publishedAt->format(DATE_RFC3339),
            'data' => $this->data,
        ];
    }
}
