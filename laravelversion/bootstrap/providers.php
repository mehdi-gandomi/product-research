<?php

use App\Modules\TamasYar\Providers\TamasYarPanelProvider;
use App\Modules\TamasYar\Providers\TamasYarServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\Filament\AdminPanelProvider;

return [
    AppServiceProvider::class,
    AdminPanelProvider::class,
    // Tamas Yar module (extractable; see docs/module-extraction-fa.md).
    TamasYarServiceProvider::class,
    TamasYarPanelProvider::class,
];
