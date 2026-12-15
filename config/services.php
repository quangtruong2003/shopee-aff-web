<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    // Override Laravel's built-in Resend service configuration.
    'resend' => null,

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', env('APP_URL', 'http://localhost').'/auth/google/callback'),
    ],

    'cloudflare_admin_access' => [
        'credentials_file' => storage_path('app/private/cloudflare-admin-access.json'),
    ],

    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'bot_username' => env('TELEGRAM_BOT_USERNAME'),
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
        'mini_app_enabled' => env('TELEGRAM_MINI_APP_ENABLED', false),
        'shopping_bulk_enabled' => env('TELEGRAM_SHOPPING_BULK_ENABLED', false),
        'price_alerts_enabled' => env('TELEGRAM_PRICE_ALERTS_ENABLED', false),
        'financial_writes_enabled' => env('TELEGRAM_FINANCIAL_WRITES_ENABLED', false),
        'withdrawals_enabled' => env('WITHDRAWALS_ENABLED', true),
        'admin_commands_enabled' => env('TELEGRAM_ADMIN_COMMANDS_ENABLED', false),
        'outbox_enabled' => env('TELEGRAM_OUTBOX_ENABLED', false),
        'order_notifications_enabled' => env('TELEGRAM_ORDER_NOTIFICATIONS_ENABLED', true),
        'account_merge_enabled' => env('TELEGRAM_ACCOUNT_MERGE_ENABLED', false),
    ],

];
