<?php

namespace App\Modules\TamasYar\Filament;

use App\Modules\TamasYar\Filament\Pages\MissedCallQueue;
use Filament\Contracts\Plugin;
use Filament\Panel;

/**
 * Filament plugin entry: add ->plugin(TamasYarPlugin::make()) to any
 * panel (the module's own standalone panel, or a host panel) to get the
 * missed-call queue page inside it.
 */
class TamasYarPlugin implements Plugin
{
    public static function make(): static
    {
        return app(static::class);
    }

    public function getId(): string
    {
        return 'tamasyar';
    }

    public function register(Panel $panel): void
    {
        $panel->pages([MissedCallQueue::class]);
    }

    public function boot(Panel $panel): void {}
}
