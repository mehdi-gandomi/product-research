<?php

namespace App\Modules\TamasYar\Console;

use App\Modules\TamasYar\TamasYar;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Scheduled auto-send sweep (every 15 minutes from the module
 * provider): for each shop with the module and auto-send on, send the
 * default template to open calls that never got an automatic message.
 * Business hours, the daily cap and the reply/recovery stop are
 * enforced inside TamasYar::sendMessage; without channel keys every
 * send is a logged mock and nothing leaves the server.
 */
class AutoSendCommand extends Command
{
    protected $signature = 'tamasyar:auto-send {shop? : Only this shop id}';

    protected $description = 'Send Tamas Yar automatic follow-up messages (mock without channel keys)';

    public function handle(): int
    {
        if (! Schema::hasTable('tamasyar_settings')) {
            return self::SUCCESS;
        }
        $shops = DB::table('tamasyar_settings')
            ->where('key', TamasYar::MODULE_KEY)->where('value', '1')
            ->when($this->argument('shop'), fn ($query, $shop) => $query->where('shop_id', (int) $shop))
            ->pluck('shop_id');
        foreach ($shops as $shop) {
            $counts = (new TamasYar((int) $shop))->autoSendDue();
            $this->info("shop $shop: ".json_encode($counts));
        }

        return self::SUCCESS;
    }
}
