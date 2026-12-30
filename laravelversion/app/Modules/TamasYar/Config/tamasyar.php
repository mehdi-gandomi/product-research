<?php

use App\HostAdapters\TamasYarCustomerDirectory;
use App\HostAdapters\TamasYarOrderGateway;
use App\HostAdapters\TamasYarTeamDirectory;

return [
    /*
     * Webhook secret fallback for a self-hosted single shop. The panel
     * setting (encrypted, per shop) wins; only the variable name lives
     * in .env.example, never a real value in the repository.
     */
    'webhook_secret' => env('TAMASYAR_WEBHOOK_SECRET'),

    /*
     * Host contract bindings. In this host they point at the adapters in
     * app/HostAdapters; a standalone install points them at its own
     * implementations (or null, where the module degrades gracefully).
     */
    'contracts' => [
        'customer_directory' => TamasYarCustomerDirectory::class,
        'team_directory' => TamasYarTeamDirectory::class,
        'order_gateway' => TamasYarOrderGateway::class,
        'messenger' => null,
    ],

    /*
     * Phase 2 channel endpoints/keys, env fallback only: the encrypted
     * panel settings win, and with neither set the messenger is the
     * mock (nothing is sent). Only variable names live in .env.example.
     */
    'messenger' => [
        'sms_url' => env('TAMASYAR_SMS_URL'),
        'sms_key' => env('TAMASYAR_SMS_KEY'),
        'sms_sender' => env('TAMASYAR_SMS_SENDER'),
        'whatsapp_url' => env('TAMASYAR_WHATSAPP_URL'),
        'whatsapp_key' => env('TAMASYAR_WHATSAPP_KEY'),
        'whatsapp_sender' => env('TAMASYAR_WHATSAPP_SENDER'),
        'telegram_url' => env('TAMASYAR_TELEGRAM_URL'),
        'telegram_key' => env('TAMASYAR_TELEGRAM_KEY'),
        'telegram_sender' => env('TAMASYAR_TELEGRAM_SENDER'),
        'bale_url' => env('TAMASYAR_BALE_URL'),
        'bale_key' => env('TAMASYAR_BALE_KEY'),
        'bale_sender' => env('TAMASYAR_BALE_SENDER'),
    ],

    /* Filament panel id/path for the standalone module panel. */
    'panel' => ['id' => 'tamasyar', 'path' => 'tamasyar'],
];
