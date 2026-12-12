<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Admin integration inventory
|--------------------------------------------------------------------------
|
| This is a code-owned catalogue of integration touchpoints confirmed in
| the repository. It is not a secrets store, connection registry, health
| probe, or provider configuration. Runtime state remains unobserved until
| a provider-specific adapter and credential reference are explicitly wired.
|
*/

return [
    [
        'key' => 'finance.integration_health',
        'name_en' => 'Finance Integration Health Service',
        'name_am' => 'የፋይናንስ ውህደት ጤና አገልግሎት',
        'category' => 'internal_service',
        'direction' => 'internal',
        'capabilities' => ['health_summary'],
        'implementation' => 'MaaleArna\\Arna\\Core\\Domains\\Finance\\Services\\FinanceIntegrationHealthService',
        'connection_state' => 'not_configured',
        'health_state' => 'not_observed',
        'credential_state' => 'not_applicable',
        'evidence_state' => 'code_reference_only',
        'mutations_enabled' => false,
    ],
    [
        'key' => 'finance.intelligence_provider',
        'name_en' => 'Finance Intelligence Provider Contract',
        'name_am' => 'የፋይናንስ ብልህነት አቅራቢ ውል',
        'category' => 'internal_service',
        'direction' => 'internal',
        'capabilities' => ['financial_intelligence'],
        'implementation' => 'MaaleArna\\Arna\\Core\\Domains\\Finance\\Services\\UnavailableFinanceIntelligenceProvider',
        'connection_state' => 'not_configured',
        'health_state' => 'not_observed',
        'credential_state' => 'not_applicable',
        'evidence_state' => 'fallback_implementation_reference',
        'mutations_enabled' => false,
    ],
];
