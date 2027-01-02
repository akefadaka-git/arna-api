<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\V2\Contracts;

use InvalidArgumentException;

final readonly class DashboardSafeError
{
    public const CODES = [
        'UNAUTHENTICATED', 'ACCESS_DENIED', 'NOT_FOUND', 'INVALID_REQUEST',
        'UNSUPPORTED_VERSION', 'RATE_LIMITED', 'SERVICE_UNAVAILABLE', 'INTERNAL_ERROR',
    ];

    public function __construct(public string $code, public string $correlationId, public ?string $messageKey = null)
    {
        if (! in_array($this->code, self::CODES, true)) {
            throw new InvalidArgumentException('Unsupported safe dashboard error code.');
        }

        if (strlen($this->correlationId) < 8 || strlen($this->correlationId) > 128 || trim($this->correlationId) === '') {
            throw new InvalidArgumentException('Safe dashboard errors require an opaque correlation ID.');
        }

        if ($this->messageKey !== null && (trim($this->messageKey) === '' || strlen($this->messageKey) > 160)) {
            throw new InvalidArgumentException('Safe dashboard error message key is invalid.');
        }
    }

    public function toArray(): array
    {
        return ['code' => $this->code, 'correlation_id' => $this->correlationId, 'message_key' => $this->messageKey];
    }
}
