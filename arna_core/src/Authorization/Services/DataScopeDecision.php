<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Authorization\Services;

enum DataScopeDecision: string
{
    case NOT_CONFIGURED = 'not_configured';
    case ALLOW = 'allow';
    case DENY = 'deny';
}
