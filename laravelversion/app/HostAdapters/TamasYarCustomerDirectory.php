<?php

namespace App\HostAdapters;

use App\Modules\TamasYar\Contracts\CustomerDirectory;
use Illuminate\Support\Facades\DB;

/**
 * Host adapter: Tamas Yar's customer lookup against Sefaresh Yar tables.
 * This file stays with the host when the module is extracted.
 */
class TamasYarCustomerDirectory implements CustomerDirectory
{
    public function findByMobile(int $shopId, string $mobile): ?array
    {
        $customer = DB::table('customers')->where('shop_id', $shopId)->where('mobile', $mobile)->first();

        return $customer === null ? null : ['id' => (int) $customer->id, 'name' => $customer->name];
    }

    public function hasOrders(int $shopId, int $customerId): bool
    {
        return DB::table('orders')->where('shop_id', $shopId)->where('customer_id', $customerId)->exists();
    }
}
