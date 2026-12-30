<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Contracts;

use DateTimeImmutable;
use InvalidArgumentException;

/** Immutable, typed result returned by an allow-listed read-only provider. */
final readonly class DashboardWidgetProviderResult
{
    public function __construct(
        public DashboardWidgetProviderStatus $status,
        public mixed $value,
        public ?DateTimeImmutable $observedAt,
    ) {
        if ($status === DashboardWidgetProviderStatus::Available && $observedAt === null) {
            throw new InvalidArgumentException('Available provider results require observedAt.');
        }
        if ($status !== DashboardWidgetProviderStatus::Available && $value !== null) {
            throw new InvalidArgumentException('Empty and not-applicable provider results cannot carry a value.');
        }
    }

    public static function available(mixed $value, DateTimeImmutable $observedAt): self
    {
        return new self(DashboardWidgetProviderStatus::Available, $value, $observedAt);
    }

    public static function empty(?DateTimeImmutable $observedAt = null): self
    {
        return new self(DashboardWidgetProviderStatus::Empty, null, $observedAt);
    }

    public static function notApplicable(): self
    {
        return new self(DashboardWidgetProviderStatus::NotApplicable, null, null);
    }
}
