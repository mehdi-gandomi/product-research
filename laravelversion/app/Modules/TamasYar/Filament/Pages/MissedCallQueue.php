<?php

namespace App\Modules\TamasYar\Filament\Pages;

use App\Modules\TamasYar\TamasYar;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;

/**
 * The module's Filament queue page: the report summary, the unified
 * filters (status / source / search / overdue-only) and callback
 * reminders. Row actions (assign, send, convert, templates, import,
 * simulator, settings) live in the workspace «تماس‌یار» tab, which is
 * the one unified panel surface; this page is the standalone-panel
 * view of the same queue and report. Works in the standalone tamasyar
 * panel and in any host panel that registers TamasYarPlugin.
 */
class MissedCallQueue extends Page
{
    protected string $view = 'tamasyar::filament.queue';

    protected static ?string $slug = 'missed-calls';

    public ?string $status = null;

    public ?string $source = null;

    public ?string $search = null;

    public bool $overdueOnly = false;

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
        $enabled = $module->enabled();

        return [
            'enabled' => $enabled,
            'report' => $enabled ? $module->report() : null,
            'calls' => $enabled
                ? $module->queue($this->status, null, $this->source, $this->search, $this->overdueOnly)
                : collect(),
            'dueCallbacks' => $enabled ? $module->dueCallbacks() : collect(),
        ];
    }
}
