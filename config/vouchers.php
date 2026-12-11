<?php

return [
    // Enable data sources only once their commercial reuse terms have been confirmed.
    'accesstrade_token' => env('ACCESSTRADE_API_TOKEN'),
    'accesstrade_merchant' => env('ACCESSTRADE_SHOPEE_MERCHANT'),
    'addlivetag_enabled' => env('ADDLIVETAG_VOUCHERS_ENABLED', false),
    'fresh_minutes' => 30,
    'retention_hours' => 24,
];
