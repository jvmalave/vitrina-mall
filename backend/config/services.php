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

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],
    'superadmin_whatsapp' => env('SUPERADMIN_WHATSAPP_PHONE', '+584122722086'),
    'whatsapp' => [
        'driver'          => env('WHATSAPP_DRIVER', 'evolution'),
        'api_version'     => env('WHATSAPP_API_VERSION', 'v20.0'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID', ''),
        'access_token'    => env('WHATSAPP_ACCESS_TOKEN', ''),
        'template_name'   => env('WHATSAPP_TEMPLATE_NAME', 'order_confirmation_v1'),
        'template_lang'   => env('WHATSAPP_TEMPLATE_LANG', 'es'),
        'evolution'       => [
            'base_url' => env('EVOLUTION_API_BASE_URL', 'http://evolution_api:8080'),
            'api_key'  => env('EVOLUTION_API_KEY', 'VitrinaMallEvoKey2026!'),
            'instance' => env('EVOLUTION_INSTANCE_NAME', 'vitrina_mall_main'),
            'timeout'  => (int) env('EVOLUTION_API_TIMEOUT', 15),
        ],
    ],


    'gemini' => [
        'api_key' => env('GEMINI_API_KEY', ''),
        'model' => env('GEMINI_MODEL', 'gemini-2.5-flash'),
    ],
];
