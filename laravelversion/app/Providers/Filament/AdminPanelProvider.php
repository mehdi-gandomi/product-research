<?php

namespace App\Providers\Filament;

use App\Filament\Auth\RegisterShop;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationItem;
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

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->registration(RegisterShop::class)
            ->profile()
            ->font('Vazir', url: '/font.css', provider: LocalFontProvider::class)
            ->brandName(fn () => __('shop.app.name'))
            ->databaseNotifications()
            ->navigationItems([
                NavigationItem::make(fn () => __('shop.tabs.orders'))->url('/workspace?tab=orders'),
                NavigationItem::make(fn () => __('shop.tabs.board'))->url('/workspace?tab=board'),
                NavigationItem::make(fn () => __('shop.tabs.new'))->url('/workspace?tab=new')->visible(fn () => auth()->user()?->role !== 'finance'),
                NavigationItem::make(fn () => __('shop.tabs.inbox'))->url('/workspace?tab=inbox'),
                NavigationItem::make(fn () => __('shop.nav.inventory_capacity'))->url('/workspace?tab=inventory'),
                NavigationItem::make(fn () => __('shop.nav.review_receipts'))->url('/workspace?tab=finance'),
                NavigationItem::make(fn () => __('shop.nav.sales_report'))->url('/workspace?tab=reports'),
                NavigationItem::make(fn () => __('shop.tabs.team'))->url('/workspace?tab=team'),
            ])
            ->colors([
                'primary' => Color::Teal,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                AccountWidget::class,

            ])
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
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
