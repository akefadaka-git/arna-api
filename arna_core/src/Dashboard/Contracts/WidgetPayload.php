<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Contracts;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class WidgetPayload
{
    /** @param array<string, mixed> $data */
    public function __construct(
        public string $schemaVersion,
        public DateTimeImmutable $generatedAt,
        public array $data,
    ) {
        if (!preg_match('/^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$/', $schemaVersion)) {
            throw new InvalidArgumentException('Widget response schema versions must use semantic versioning.');
        }
    }
}
