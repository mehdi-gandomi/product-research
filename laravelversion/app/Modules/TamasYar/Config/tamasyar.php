<?php

use App\HostAdapters\TamasYarCustomerDirectory;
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
        'order_gateway' => null,
        'messenger' => null,
    ],

    /* Filament panel id/path for the standalone module panel. */
    'panel' => ['id' => 'tamasyar', 'path' => 'tamasyar'],
];
