<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Contracts;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Immutable scope resolved by trusted API middleware/policy before provider execution.
 */
final readonly class DashboardWidgetProviderContext
{
    public function __construct(
        public ?int $tenantId,
        public ?int $legalEntityId,
        public ?string $currencyCode,
        public DateTimeImmutable $asOf,
    ) {
        if ($tenantId !== null && $tenantId < 1) {
            throw new InvalidArgumentException('tenantId must be a positive identifier or null.');
        }
        if ($legalEntityId !== null && $legalEntityId < 1) {
            throw new InvalidArgumentException('legalEntityId must be a positive identifier or null.');
        }
        if ($tenantId === null && ($legalEntityId !== null || $currencyCode !== null)) {
            throw new InvalidArgumentException('Entity and currency scope require a resolved tenant.');
        }
        if ($currencyCode !== null && preg_match('/^[A-Z]{3}$/D', $currencyCode) !== 1) {
            throw new InvalidArgumentException('currencyCode must be an uppercase ISO 4217 code or null.');
        }
    }
}
