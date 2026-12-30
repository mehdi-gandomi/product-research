<?php

return [
    'speech' => ['python' => env('STT_PYTHON', storage_path('app/private/asr-env/Scripts/python.exe'))],
    'draft' => ['url' => env('LLM_CHAT_URL', 'http://127.0.0.1:11434/v1/chat/completions'), 'model' => env('LLM_MODEL', 'qwen2.5:0.5b'), 'key' => env('LLM_API_KEY')],
    // Nobat Yar deposit gateway / card-to-card / SMS. The panel setting
    // (encrypted) wins; these env names are only a self-hosted fallback.
    'nobatyar' => [
        'gateway_url' => env('NOBATYAR_GATEWAY_URL'),
        'gateway_verify_url' => env('NOBATYAR_GATEWAY_VERIFY_URL'),
        'gateway_key' => env('NOBATYAR_GATEWAY_KEY'),
        'card_number' => env('NOBATYAR_CARD_NUMBER'),
        'card_holder' => env('NOBATYAR_CARD_HOLDER'),
        'sms_url' => env('NOBATYAR_SMS_URL'),
        'sms_key' => env('NOBATYAR_SMS_KEY'),
        'sms_sender' => env('NOBATYAR_SMS_SENDER'),
    ],
    // Chat order API (سفارش از چت): the encrypted panel setting wins;
    // this env secret is only a fallback for the named shop.
    'chat_order' => [
        'shop' => (int) env('CHAT_ORDER_SHOP_ID', 1),
        'secret' => env('CHAT_ORDER_API_SECRET'),
    ],
    'social' => [
        'shop' => (int) env('SOCIAL_SHOP_ID', 1),
        'telegram' => env('TELEGRAM_WEBHOOK_SECRET'),
        'bale' => env('BALE_WEBHOOK_SECRET'),
        'instagram' => env('INSTAGRAM_APP_SECRET'),
        'whatsapp' => env('WHATSAPP_APP_SECRET'),
        'verify' => env('META_VERIFY_TOKEN'),
        'tokens' => ['telegram' => env('TELEGRAM_BOT_TOKEN'), 'bale' => env('BALE_BOT_TOKEN'), 'instagram' => env('INSTAGRAM_ACCESS_TOKEN'), 'whatsapp' => env('WHATSAPP_ACCESS_TOKEN')],
        'endpoints' => ['instagram' => env('INSTAGRAM_MESSAGES_URL'), 'whatsapp' => env('WHATSAPP_MESSAGES_URL')],
    ],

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

];
