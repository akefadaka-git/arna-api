<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\Contracts;

enum DashboardWidgetProviderStatus: string
{
    case Available = 'available';
    case Empty = 'empty';
    case NotApplicable = 'not_applicable';
}
