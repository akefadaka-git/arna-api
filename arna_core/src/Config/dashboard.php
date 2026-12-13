<?php
declare(strict_types=1);
return [
    'families' => [[
        'schema_version' => '1.0.0',
        'family_id' => 'db02.executive',
        'audiences' => ['ceo', 'president', 'finance_manager'],
        'widgets' => [[
            'id' => 'executive.overview',
            'provider' => 'executive.overview',
            'permission' => 'dashboard.executive.view',
            'audiences' => ['ceo', 'president', 'finance_manager'],
            'scope' => ['tenant' => 'required', 'legal_entity' => 'not_applicable', 'currency' => 'not_applicable'],
            'freshness' => ['max_age_seconds' => 300],
            'cache' => ['mode' => 'private_no_store'],
            'empty_state' => 'unavailable',
            'lineage' => ['domain' => 'executive', 'source_key' => 'overview', 'calculation_version' => 'v1'],
        ]],
    ]],
];