<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\V2\Contracts;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class DashboardResponseEnvelope
{
    public const SCHEMA_VERSION = '2.0.0';

    public function __construct(
        public string $requestId,
        public DateTimeImmutable $generatedAt,
        public DashboardEffectiveContext $context,
        public array $data,
        public array $meta = [],
    ) {
        if (trim($this->requestId) === '' || strlen($this->requestId) > 128) {
            throw new InvalidArgumentException('A bounded server request ID is required.');
        }
    }

    public function toArray(): array
    {
        return [
            'schema_version' => self::SCHEMA_VERSION,
            'request_id' => $this->requestId,
            'generated_at' => $this->generatedAt->format(DATE_RFC3339),
            'context' => $this->context->toArray(),
            'data' => $this->data,
            'meta' => $this->meta,
        ];
    }
}
