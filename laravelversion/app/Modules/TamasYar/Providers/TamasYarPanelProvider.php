<?php

namespace App\Modules\TamasYar\Providers;

use App\Modules\TamasYar\Filament\TamasYarPlugin;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Widgets\AccountWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * The module's own Filament panel (id/path from config/tamasyar.php), so
 * Tamas Yar runs standalone and can be lifted into an independent
 * Laravel+Filament project. Inside Sefaresh Yar the same queue also
 * appears as the workspace «تماس‌یار» tab.
 */
class TamasYarPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id((string) config('tamasyar.panel.id', 'tamasyar'))
            ->path((string) config('tamasyar.panel.path', 'tamasyar'))
            ->login()
            ->font('Vazir', url: '/font.css', provider: LocalFontProvider::class)
            ->brandName(fn () => __('tamasyar::tamasyar.title'))
            ->colors(['primary' => Color::Teal])
            ->plugin(TamasYarPlugin::make())
            ->pages([Dashboard::class])
            ->widgets([AccountWidget::class])
            ->middleware([
                DisableBladeIconComponents::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                AuthenticateSession::class,
                SubstituteBindings::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([Authenticate::class]);
    }
}
