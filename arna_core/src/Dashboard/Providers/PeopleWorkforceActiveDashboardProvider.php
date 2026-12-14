<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Providers;

use DateTimeImmutable;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProvider;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderContext;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderFailure;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderFailureCode;
use MaaleArna\Arna\Core\Dashboard\Contracts\DashboardWidgetProviderResult;
use MaaleArna\Arna\Core\Domains\People\Services\WorkforceAggregateProvider;

final class PeopleWorkforceActiveDashboardProvider implements DashboardWidgetProvider
{
    public function __construct(private readonly WorkforceAggregateProvider $workforce) {}

    public function key(): string
    {
        return 'people.workforce.active';
    }

    public function provide(DashboardWidgetProviderContext $context): DashboardWidgetProviderResult
    {
        if ($context->tenantId === null) {
            throw new DashboardWidgetProviderFailure(DashboardWidgetProviderFailureCode::Failed);
        }

        $count = $this->workforce->activeEmployeeCount($context->tenantId);
        return DashboardWidgetProviderResult::available(
            ['active_count' => $count],
            new DateTimeImmutable('now'),
        );
    }
}
