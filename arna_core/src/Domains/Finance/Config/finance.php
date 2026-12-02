<?php

declare(strict_types=1);

/**
 * Finance domain integration defaults.
 *
 * Preserve the historical /api/finance URL contract while routing and
 * migration ownership remain inside the Finance domain.
 */
return [
    'enabled' => true,
    'chart_of_accounts_v1' => require __DIR__ . '/chart_of_accounts_v1.php',
    'control_account_ownership_v1' => require __DIR__ . '/control_account_ownership_v1.php',
    'policy_approval_requirements_v1' => require __DIR__ . '/finance_policy_approval_requirements_v1.php',
    'routes' => [
        'middleware' => ['api', 'auth:sanctum', 'tenant.membership'],
        'prefix' => 'api/finance',
        'name_prefix' => 'api.finance.',
    ],
];
