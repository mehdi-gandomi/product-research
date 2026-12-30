<?php

namespace App\HostAdapters;

use App\Modules\TamasYar\Contracts\TeamDirectory;
use Illuminate\Support\Facades\DB;

/**
 * Host adapter: shop existence and assignee validation against Sefaresh
 * Yar tables. This file stays with the host when the module is extracted.
 */
class TamasYarTeamDirectory implements TeamDirectory
{
    public function shopExists(int $shopId): bool
    {
        return DB::table('shops')->where('id', $shopId)->exists();
    }

    public function userExists(int $shopId, int $userId): bool
    {
        return DB::table('users')->where('shop_id', $shopId)->where('id', $userId)->exists();
    }
}
