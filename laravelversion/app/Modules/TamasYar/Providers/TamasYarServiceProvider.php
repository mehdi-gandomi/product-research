<?php

namespace App\Modules\TamasYar\Providers;

use App\Modules\TamasYar\Console\AutoSendCommand;
use App\Modules\TamasYar\Contracts\CustomerDirectory;
use App\Modules\TamasYar\Contracts\Messenger;
use App\Modules\TamasYar\Contracts\OrderGateway;
use App\Modules\TamasYar\Contracts\TeamDirectory;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Registers the whole module: config, translations, views, routes,
 * migrations and the host-contract bindings. Extracting the module is
 * copying app/Modules/TamasYar and registering this provider (plus
 * TamasYarPanelProvider for its Filament panel) in the new project.
 */
class TamasYarServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../Config/tamasyar.php', 'tamasyar');

        $bindings = [
            CustomerDirectory::class => config('tamasyar.contracts.customer_directory'),
            TeamDirectory::class => config('tamasyar.contracts.team_directory'),
            OrderGateway::class => config('tamasyar.contracts.order_gateway'),
            Messenger::class => config('tamasyar.contracts.messenger'),
        ];
        foreach ($bindings as $contract => $adapter) {
            if (is_string($adapter) && class_exists($adapter)) {
                $this->app->bind($contract, $adapter);
            }
        }
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'tamasyar');
        $this->loadViewsFrom(__DIR__.'/../Resources/views', 'tamasyar');
        $this->loadRoutesFrom(__DIR__.'/../Routes/web.php');
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        if ($this->app->runningInConsole()) {
            $this->commands([AutoSendCommand::class]);
            // Auto-send sweep; shops with the module/auto-send off are
            // skipped inside the command, and mock is the default.
            Schedule::command('tamasyar:auto-send')->everyFifteenMinutes();
        }
    }
}
