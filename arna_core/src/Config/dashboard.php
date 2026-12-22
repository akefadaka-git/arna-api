<?php
declare(strict_types=1);

use MaaleArna\Arna\Core\Dashboard\Providers\PeopleWorkforceActiveDashboardProvider;

return [
    'provider_budgets' => [
        'per_provider_ms' => 1200,
        'family_total_ms' => 2000,
    ],
    'v2_nodes' => [],
    // Server-owned IDs only; empty until publication approval is recorded.
    'v2_public_allowlists' => [],
    'families' => [[
        'schema_version' => '1.1.0',
        'family_id' => 'db02.executive',
        'entry_permission' => 'dashboard.executive.view',
        'audiences' => ['ceo', 'president', 'finance_manager'],
        'widgets' => [[
            'id' => 'people.workforce.active',
            'provider' => 'people.workforce.active',
            'permission' => 'people.workforce.view',
            'audiences' => ['ceo', 'president', 'finance_manager'],
            'scope' => ['tenant' => 'required', 'legal_entity' => 'not_applicable', 'currency' => 'not_applicable'],
            'freshness' => ['max_age_seconds' => 300],
            'cache' => ['mode' => 'private_no_store'],
            'empty_state' => 'unavailable',
            'lineage' => ['domain' => 'people', 'source_key' => 'workforce.active_employee_count', 'calculation_version' => 'v1'],
        ]],
    ]],
];
