<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Contracts;

use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Dashboard\Security\DashboardRuntimeContext;

/**
 * Internal authorization seam used by the provider executor.
 *
 * Implementations must enforce family entry before the widget permission.
 */
interface DashboardWidgetExecutionAuthorizer
{
    /** @param array<string,mixed> $manifest */
    public function allowsWidget(
        User $user,
        DashboardRuntimeContext $context,
        array $manifest,
        string $widgetId,
    ): bool;
}
