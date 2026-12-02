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

    'vk_id' => [
        'app_id' => (int) env('VK_ID_APP_ID', 54581959),
        'redirect_url' => env('VK_ID_REDIRECT_URL', env('APP_URL', 'http://localhost:8080')),
        'scope' => env('VK_ID_SCOPE', 'notify friends photos audio video stories pages status notes messages wall ads offline docs groups notifications stats email market phone'),
    ],

    'ollama' => [
        'api_key' => env('OLLAMA_API_KEY'),
        'base_url' => env('OLLAMA_BASE_URL', 'https://api.ollama.com'),
        'model' => env('OLLAMA_MODEL', 'deepseek-v4-flash'),
    ],

];
