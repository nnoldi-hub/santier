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

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // RO e-Factura through ANAF OAuth. The client id / secret come from the
    // "Profil OAuth" of the application registered in the ANAF portal.
    'anaf' => [
        'client_id' => env('ANAF_CLIENT_ID'),
        'client_secret' => env('ANAF_CLIENT_SECRET'),
        'redirect' => env('ANAF_REDIRECT_URI'),
        // prod | test (api.anaf.ro/test has no real invoices)
        'environment' => env('ANAF_ENVIRONMENT', 'prod'),
        'oauth_url' => env('ANAF_OAUTH_URL', 'https://logincert.anaf.ro/anaf-oauth2/v1'),
        'api_url' => env('ANAF_API_URL', 'https://api.anaf.ro'),
    ],

    'invoice_ocr' => [
        'driver' => env('INVOICE_OCR_DRIVER', 'mock'),
        'ocrspace_api_key' => env('OCRSPACE_API_KEY'),
    ],

];
