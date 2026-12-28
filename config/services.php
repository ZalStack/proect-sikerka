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

    'english_today' => [
        'base_url' => env('ENGLISH_TODAY_API_URL', 'https://englishtoday.read1kpmseikhlasnya.com/api'),
    ],

    /*
    | API eksternal aplikasi SUDOKU.
    | Bila kosong, seluruh route /api/* DITOLAK (fail-closed) — bukan
    | dilewati autentikasinya seperti perilaku lama.
    */
    'sudoku' => [
        'api_key' => (string) env('SUDOKU_API_KEY', ''),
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

    'pamer_suku' => [
        'base_url' => env('PAMERSUKU_API_URL', 'https://pamersuku.read1kpmseikhlasnya.com/api/external'),
        'site_url' => env('PAMERSUKU_SITE_URL', 'https://pamersuku.read1kpmseikhlasnya.com'),
        'key' => env('PAMERSUKU_API_KEY'),
    ],
];
