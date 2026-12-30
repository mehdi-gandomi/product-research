<?php

namespace App\Modules\TamasYar\Filament\Pages;

use App\Modules\TamasYar\TamasYar;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;

/**
 * The module's Filament queue page (read-only list plus callback reminders;
 * the full panel actions land in phase 3). Works in the standalone tamasyar
 * panel and in any host panel that registers TamasYarPlugin.
 */
class MissedCallQueue extends Page
{
    protected string $view = 'tamasyar::filament.queue';

    protected static ?string $slug = 'missed-calls';

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('tamasyar::tamasyar.title');
    }

    public function getTitle(): string|Htmlable
    {
        return __('tamasyar::tamasyar.title');
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->shop_id !== null && auth()->user()?->role !== 'finance';
    }

    protected function getViewData(): array
    {
        $module = new TamasYar((int) auth()->user()->shop_id);

        return [
            'enabled' => $module->enabled(),
            'calls' => $module->enabled() ? $module->queue() : collect(),
            'dueCallbacks' => $module->enabled() ? $module->dueCallbacks() : collect(),
        ];
    }
}
