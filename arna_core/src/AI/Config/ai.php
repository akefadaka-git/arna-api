<?php

declare(strict_types=1);

return [
    'execution' => [
        'enabled' => (bool) env('ARNA_AI_EXECUTION_ENABLED', false),
        'max_input_tokens' => (int) env('ARNA_AI_MAX_INPUT_TOKENS', 2048),
        'max_output_tokens' => (int) env('ARNA_AI_MAX_OUTPUT_TOKENS', 2048),
        'monthly_budget_etb' => (float) env('ARNA_AI_MONTHLY_BUDGET_ETB', 0),
        'approved_budget_etb' => 0.0,
    ],
    'provider' => [
        'enabled' => false,
        'name' => null,
        'egress_enabled' => false,
    ],
    'documents' => [
        'ingestion_enabled' => (bool) env('ARNA_AI_DOCUMENT_INGESTION_ENABLED', false),
        'max_source_bytes' => (int) env('ARNA_AI_DOCUMENT_MAX_SOURCE_BYTES', 26214400),
        'languages' => ['amh', 'eng'],
        'default_language_order' => 'amh+eng',
        'supported_mime_types' => [
            'application/pdf',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'image/jpeg',
            'image/png',
            'image/tiff',
        ],
        'ocr' => [
            'worker_enabled' => (bool) env('ARNA_AI_OCR_WORKER_ENABLED', false),
            'endpoint' => env('ARNA_AI_OCR_WORKER_ENDPOINT'),
            'shared_secret' => env('ARNA_AI_OCR_WORKER_SECRET'),
            'max_pages' => 20,
            'dpi' => 200,
            'timeout_seconds' => 45,
            'allowed_languages' => ['amh', 'eng'],
        ],
        'docx' => [
            'max_zip_entries' => 256,
            'max_xml_bytes' => 8388608,
            'max_expanded_bytes' => 209715200,
        ],
    ],
];
