<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Contracts;

enum DashboardWidgetProviderFailureCode: string
{
    case Timeout = 'PROVIDER_TIMEOUT';
    case Failed = 'PROVIDER_FAILED';
    case NotConfigured = 'PROVIDER_NOT_CONFIGURED';
}
