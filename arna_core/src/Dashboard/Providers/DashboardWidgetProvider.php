<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Providers;

use MaaleArna\Arna\Core\Dashboard\Contracts\WidgetContract;
use MaaleArna\Arna\Core\Dashboard\Contracts\WidgetExecutionContext;
use MaaleArna\Arna\Core\Dashboard\Contracts\WidgetPayload;

interface DashboardWidgetProvider
{
    public function contract(): WidgetContract;

    /** Registration is not activation; providers must explicitly opt in. */
    public function enabled(): bool;

    /**
     * Implementations must enforce tenant/entity scoping and must return only
     * data authorized for the supplied actor. Never return raw model objects.
     */
    public function provide(WidgetExecutionContext $context): WidgetPayload;
}
