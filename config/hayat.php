<?php

return [
    'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),

    'registration' => [
        'require_email_dns' => env('HAYAT_REQUIRE_EMAIL_DNS', true),
    ],

    'identity_hash_key' => env('HAYAT_IDENTITY_HASH_KEY', env('APP_KEY')),

    'email_verification' => [
        'code_length' => 6,
        'fixed_code' => env('HAYAT_FIXED_VERIFICATION_CODE'),
        'expires_minutes' => 10,
        'max_attempts' => 5,
        'resend_after_seconds' => 60,
    ],

    'access_token_expiration_minutes' => env('HAYAT_ACCESS_TOKEN_EXPIRATION', 10080),
];
