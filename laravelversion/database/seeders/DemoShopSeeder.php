<?php

namespace Database\Seeders;

use App\Models\User;
use App\Store;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Sample shop from the ready-made JSON file next to this seeder.
 * Idempotent: running it twice creates nothing new. The demo login is only
 * created when DEMO_USER_PASSWORD is set in the local .env.
 */
class DemoShopSeeder extends Seeder
{
    public function run(): void
    {
        $data = json_decode((string) file_get_contents(__DIR__.'/data/demo-shop.json'), true, flags: JSON_THROW_ON_ERROR);
        $shopId = DB::table('shops')->where('name', $data['shop']['name'])->value('id')
            ?? DB::table('shops')->insertGetId(['name' => $data['shop']['name']]);
        $store = new Store((int) $shopId);

        foreach ($data['products'] as $product) {
            $existing = $store->rows('products')->where('sku', $product['sku'])->first();
            $productId = $existing?->id ?? $store->apply('product', [
                'name' => $product['name'], 'sku' => $product['sku'],
                'price' => $product['price'], 'stock' => $product['stock'],
            ]);
            foreach ($product['variants'] as $variant) {
                if (! $store->rows('product_variants')->where('product_id', $productId)->where('label', $variant['label'])->exists()) {
                    $store->apply('variant', ['product_id' => $productId] + $variant);
                }
            }
        }

        foreach ($data['orders'] as $order) {
            $dueInDays = $order['due_in_days'];
            unset($order['due_in_days']);
            $store->apply('order', $order + [
                'qty' => 1,
                'due_at' => today()->addDays($dueInDays)->toDateString(),
            ]);
        }

        $password = env('DEMO_USER_PASSWORD');
        if ($password && ! User::where('email', 'demo@example.test')->exists()) {
            $user = new User;
            $user->forceFill([
                'name' => 'مدیر نمونه', 'email' => 'demo@example.test',
                'password' => $password, 'shop_id' => $shopId, 'role' => 'admin',
            ])->save();
        }
    }
}
