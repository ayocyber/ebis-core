<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // Free UK company register: https://developer.company-information.service.gov.uk
    'companies_house' => [
        'key' => env('COMPANIES_HOUSE_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    // Claude reads tender documents (docs/ai-plan.md). Without a key the keyword rules are used.
    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'model' => env('ANTHROPIC_MODEL', 'claude-opus-5-5'),
        'enabled' => (bool) env('AI_ENABLED', true),
        // Documents longer than this (characters) are read with the keyword rules instead, to cap the cost.
        'max_chars' => (int) env('AI_MAX_CHARS', 600000),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
