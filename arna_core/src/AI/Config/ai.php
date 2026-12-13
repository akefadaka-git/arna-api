<?php

declare(strict_types=1);

return [
    'execution' => [
        'enabled' => (bool) env('ARNA_AI_EXECUTION_ENABLED', false),
        'max_input_tokens' => (int) env('ARNA_AI_MAX_INPUT_TOKENS', 2048),
        'max_output_tokens' => (int) env('ARNA_AI_MAX_OUTPUT_TOKENS', 2048),
        'monthly_budget_etb' => (float) env('ARNA_AI_MONTHLY_BUDGET_ETB', 0),
        // Approval is a code-controlled release gate, not an environment toggle.
        'approved_budget_etb' => 0.0,
    ],
    'provider' => [
        'enabled' => false,
        'name' => null,
        'egress_enabled' => false,
    ],
];
