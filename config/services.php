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

    'bff' => [
        'shared_secret' => env('BFF_SHARED_SECRET'),
    ],

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'revalidate' => [
        'url' => env('NEXT_REVALIDATE_URL'),
        'secret' => env('REVALIDATE_SECRET'),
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

    'stripe' => [
        'secret' => env('STRIPE_KEY'),
        'payment_method_configuration' => env('STRIPE_PMC_ID'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        // Limits of one Stripe call, connecting included. StartCheckout's lock must outlast three calls.
        'timeout_seconds' => 10,
        'connect_timeout_seconds' => 5,
    ],

];
