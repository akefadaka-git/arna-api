<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Providers;

use DateTimeImmutable;
use MaaleArna\Arna\Core\Dashboard\Contracts\WidgetContract;
use MaaleArna\Arna\Core\Dashboard\Contracts\WidgetExecutionContext;
use MaaleArna\Arna\Core\Dashboard\Contracts\WidgetPayload;
use MaaleArna\Arna\Core\Domains\People\Services\WorkforceAggregateProvider;

final readonly class ExecutiveWorkforceProvider implements DashboardWidgetProvider
{
    public function __construct(private WorkforceAggregateProvider $workforce) {}

    public function contract(): WidgetContract
    {
        return new WidgetContract('people.workforce.active', '1.0.0', 'people', '1.0.0', 'people.workforce.view', 'sensitive');
    }

    public function enabled(): bool
    {
        return true;
    }

    public function provide(WidgetExecutionContext $context): WidgetPayload
    {
        return new WidgetPayload('1.0.0', new DateTimeImmutable(), [
            'active' => $this->workforce->activeEmployeeCount($context->tenantId),
        ]);
    }
}
