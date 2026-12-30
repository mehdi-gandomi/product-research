<?php

namespace Database\Seeders;

use App\EstelamYar;
use App\Store;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Sample Estelam Yar shop from the ready-made JSON price list next to this
 * seeder (تأسیسات sample). Idempotent: running it twice creates nothing new
 * and records no extra price history.
 */
class EstelamYarSeeder extends Seeder
{
    public function run(): void
    {
        $data = json_decode(
            (string) file_get_contents(__DIR__.'/data/estelam-price-list.json'),
            true, flags: JSON_THROW_ON_ERROR
        );
        $shopId = DB::table('shops')->where('name', $data['shop']['name'])->value('id')
            ?? DB::table('shops')->insertGetId(['name' => $data['shop']['name']]);
        $module = new EstelamYar(new Store((int) $shopId));
        $module->setEnabled(true);

        $listId = $module->store->rows('price_lists')
            ->where('supplier_name', $data['list']['supplier_name'])
            ->where('title', $data['list']['title'])->value('id')
            ?? $module->createList($data['list']['supplier_name'], $data['list']['title']);

        $rows = array_map(
            fn ($item, $index) => $item + ['_line' => $index + 2],
            $data['items'], array_keys($data['items'])
        );
        $module->applyImport((int) $listId, $rows, 'seed');
    }
}
