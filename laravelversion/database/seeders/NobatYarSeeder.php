<?php

namespace Database\Seeders;

use App\NobatYar;
use App\Store;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Sample Nobat Yar salon from the ready-made JSON next to this seeder
 * (services with deposits, two providers, weekly shifts, cancellation
 * policy). Idempotent: running it twice creates nothing new.
 */
class NobatYarSeeder extends Seeder
{
    public function run(): void
    {
        $data = json_decode(
            (string) file_get_contents(__DIR__.'/data/nobat-yar-salon.json'),
            true, flags: JSON_THROW_ON_ERROR
        );
        $shopId = DB::table('shops')->where('name', $data['shop']['name'])->value('id')
            ?? DB::table('shops')->insertGetId(['name' => $data['shop']['name']]);
        $store = new Store((int) $shopId);
        $module = new NobatYar($store);
        $module->setEnabled(true);
        $policy = $data['policy'];
        $module->savePolicy(
            $policy['cancel_hours'], $policy['late_forfeit_percent'],
            $policy['deposit_deadline_minutes'], $policy['reminder_hours'],
            $policy['reminder_channel'],
        );

        $serviceIds = [];
        foreach ($data['services'] as $service) {
            $serviceIds[$service['name']] = (int) ($store->rows('booking_services')
                ->where('name', $service['name'])->value('id')
                ?? $module->createService(
                    $service['name'], $service['duration_min'],
                    $service['price'], $service['deposit_amount'],
                ));
        }

        foreach ($data['providers'] as $provider) {
            $providerId = (int) ($store->rows('booking_providers')
                ->where('name', $provider['name'])->value('id')
                ?? $module->createProvider($provider['name'], $provider['mobile']));
            $module->setProviderServices($providerId, array_map(
                fn ($name) => $serviceIds[$name], $provider['services']
            ));
            foreach ($provider['shifts'] as $shift) {
                $exists = $store->rows('booking_shifts')->where('provider_id', $providerId)
                    ->where('weekday', $shift['weekday'])
                    ->where('starts_at', $shift['starts_at'])->exists();
                if (! $exists) {
                    $module->addShift($providerId, $shift['weekday'], $shift['starts_at'], $shift['ends_at']);
                }
            }
        }
    }
}
