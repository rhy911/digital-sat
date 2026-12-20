<?php

return [
    'enabled' => env('COMMERCE_ENABLED', false),
    'payments_enabled' => env('COMMERCE_PAYMENTS_ENABLED', false),
    'referral_tokens' => max(0, (int) env('COMMERCE_REFERRAL_TOKENS', 0)),
    'payos' => [
        'client_id' => env('PAYOS_CLIENT_ID'),
        'api_key' => env('PAYOS_API_KEY'),
        'checksum_key' => env('PAYOS_CHECKSUM_KEY'),
    ],
    'support' => [
        'zalo' => env('COMMERCE_SUPPORT_ZALO'),
        'facebook' => env('COMMERCE_SUPPORT_FACEBOOK'),
        'phone' => env('COMMERCE_SUPPORT_PHONE'),
        'email' => env('COMMERCE_SUPPORT_EMAIL'),
    ],
];
