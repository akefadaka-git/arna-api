<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Security;

use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetExecutionAuthorizer;

/** Adapts the accepted family/widget permission gates to the provider boundary. */
final class DashboardFamilyWidgetExecutionAuthorizer implements DashboardWidgetExecutionAuthorizer
{
    public function __construct(private readonly DashboardFamilyWidgetAuthorizer $authorizer)
    {
    }

    /** @param array<string,mixed> $manifest */
    public function allowsWidget(
        User $user,
        DashboardRuntimeContext $context,
        array $manifest,
        string $widgetId,
    ): bool {
        return $this->authorizer->allowsWidget($user, $context, $manifest, $widgetId);
    }
}
