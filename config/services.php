<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'corporate_site' => [
        'url' => env('CORPORATE_SITE_URL'),
    ],

    'corporate_media_scanner' => [
        'url' => env('CORPORATE_MEDIA_SCANNER_URL'),
        'token' => env('CORPORATE_MEDIA_SCANNER_TOKEN'),
        // Base64-encoded Ed25519 public key pinned by the API for scanner verdict verification.
        'public_key' => env('CORPORATE_MEDIA_SCANNER_PUBLIC_KEY'),
    ],

    'provider_health_alerts' => [
        'recipients' => array_values(array_filter(array_map('trim', explode(',', (string) env('PROVIDER_HEALTH_ALERT_EMAILS', ''))))),
        'cooldown_minutes' => (int) env('PROVIDER_HEALTH_ALERT_COOLDOWN_MINUTES', 30),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
