<?php

namespace Database\Seeders;

use App\DirectYar;
use App\Store;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Sample Direct Yar clothing shop from the ready-made JSON next to this
 * seeder (مانتو/شومیز with size/color variants, one sold out, and a «قیمت»
 * comment rule). Idempotent: running it twice creates nothing new.
 */
class DirectYarSeeder extends Seeder
{
    public function run(): void
    {
        $data = json_decode(
            (string) file_get_contents(__DIR__.'/data/direct-yar-clothing.json'),
            true, flags: JSON_THROW_ON_ERROR
        );
        $shopId = DB::table('shops')->where('name', $data['shop']['name'])->value('id')
            ?? DB::table('shops')->insertGetId(['name' => $data['shop']['name']]);
        $store = new Store((int) $shopId);
        $module = new DirectYar($store);
        $module->setEnabled(true);

        $productIds = [];
        foreach ($data['products'] as $product) {
            $productId = $store->rows('products')->where('sku', $product['sku'])->value('id');
            if (! $productId) {
                $productId = $store->apply('product', [
                    'name' => $product['name'],
                    'sku' => $product['sku'],
                    'price' => $product['price'],
                    'stock' => $product['stock'],
                ]);
            }
            $productIds[$product['sku']] = (int) $productId;
            foreach ($product['variants'] as $variant) {
                $exists = $store->rows('product_variants')
                    ->where('product_id', $productId)->where('label', $variant['label'])->exists();
                if (! $exists) {
                    $store->apply('variant', [
                        'product_id' => (int) $productId,
                        'label' => $variant['label'],
                        'price' => $variant['price'],
                        'stock' => $variant['stock'],
                    ]);
                }
            }
        }

        $rule = $data['rule'];
        $exists = $store->rows('ig_rules')->where('kind', 'directyar')
            ->where('name', $rule['name'])->exists();
        if (! $exists) {
            $module->createRule(
                $rule['name'],
                $rule['keywords'],
                $productIds[$rule['product_sku']],
                $rule['media_id'],
                $rule['match_type'],
                (bool) $rule['follow_gate'],
            );
        }
    }
}
