<?php

declare(strict_types=1);

namespace MaaleArna\\Arna\\Core\\Dashboard\\Security;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Immutable, request-scoped authority context for the W1.1 family runtime.
 *
 * Values are constructed only by DashboardRuntimeContextResolver from the
 * authenticated principal and trusted server-side records/attributes.
 */
final readonly class DashboardRuntimeContext
{
    public function __construct(
        public int $principalId,
        public ?int $tenantId,
        public ?int $legalEntityId,
        public ?string $currencyCode,
        public ?string $applicationSlug,
        public DateTimeImmutable $resolvedAt,
    ) {
        if ($principalId < 1) {
            throw new InvalidArgumentException('principalId must be a positive identifier.');
        }
        if ($tenantId !== null && $tenantId < 1) {
            throw new InvalidArgumentException('tenantId must be a positive identifier or null.');
        }
        if ($legalEntityId !== null && $legalEntityId < 1) {
            throw new InvalidArgumentException('legalEntityId must be a positive identifier or null.');
        }
        if ($legalEntityId !== null && $tenantId === null) {
            throw new InvalidArgumentException('Entity scope requires a resolved tenant.');
        }
        if ($currencyCode !== null && $legalEntityId === null) {
            throw new InvalidArgumentException('Currency scope requires a resolved legal entity.');
        }
        if ($currencyCode !== null && preg_match('/^[A-Z]{3}$/D', $currencyCode) !== 1) {
            throw new InvalidArgumentException('currencyCode must be an uppercase ISO currency code.');
        }
        if ($applicationSlug !== null && preg_match('/^[a-z][a-z0-9-]*$/D', $applicationSlug) !== 1) {
            throw new InvalidArgumentException('applicationSlug has an invalid format.');
        }
    }
}
