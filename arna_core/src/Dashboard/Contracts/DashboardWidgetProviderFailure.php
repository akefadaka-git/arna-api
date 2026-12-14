<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Contracts;

use RuntimeException;
use Throwable;

/** Typed provider failure; only the enum code may cross the API boundary. */
final class DashboardWidgetProviderFailure extends RuntimeException
{
    public function __construct(
        public readonly DashboardWidgetProviderFailureCode $failureCode,
        ?Throwable $previous = null,
    ) {
        parent::__construct('Dashboard widget provider failed.', 0, $previous);
    }
}
