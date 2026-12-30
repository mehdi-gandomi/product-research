<?php

namespace Database\Seeders;

use App\Modules\TamasYar\TamasYar;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Sample Tamas Yar shop from the ready-made JSON next to this seeder:
 * the module on, two labeled (نمونه) templates and five labeled sample
 * calls across the statuses (new, in progress, recovered, converted
 * to a real sample order, closed) so the queue, filters and report
 * have something to show. Sending stays mock and auto-send stays off.
 * Idempotent: running it twice creates nothing new (sample calls are
 * keyed by their sample-* external ids).
 */
class TamasYarSeeder extends Seeder
{
    public function run(): void
    {
        $data = json_decode(
            (string) file_get_contents(__DIR__.'/data/tamasyar-sample.json'),
            true, flags: JSON_THROW_ON_ERROR
        );
        $shopId = DB::table('shops')->where('name', $data['shop']['name'])->value('id')
            ?? DB::table('shops')->insertGetId(['name' => $data['shop']['name']]);
        $module = new TamasYar((int) $shopId);
        $module->setEnabled(true);
        $module->saveMessagingPolicy($data['business_name'], '', false, 'sms', 2);

        foreach ($data['templates'] as $template) {
            $exists = DB::table('tamasyar_templates')->where('shop_id', $shopId)
                ->where('name', $template['name'])->exists();
            if (! $exists) {
                $module->saveTemplate($template['name'], $template['channel'], $template['body']);
            }
        }

        foreach ($data['calls'] as $sample) {
            $calledAt = now()->subMinutes($sample['minutes_ago']);
            $result = $module->ingest([
                'external_id' => $sample['external_id'],
                'caller_number' => $sample['caller_number'],
                'caller_name' => $sample['caller_name'],
                'called_at' => $calledAt,
                'note' => $sample['note'],
            ], $sample['source']);
            if ($result['duplicate'] || $result['merged']) {
                continue;
            }
            $callId = (int) $result['call']->id;
            if (isset($sample['response_minutes'])) {
                DB::table('tamasyar_calls')->where('id', $callId)->update([
                    'first_response_at' => $calledAt->copy()->addMinutes($sample['response_minutes']),
                ]);
            }
            if ($sample['status'] === 'converted') {
                $module->convertToOrder($callId, [
                    'title' => $sample['order_title'],
                    'amount' => $sample['order_amount'],
                    'qty' => 1,
                    'note' => $sample['note'],
                ]);
            } elseif ($sample['status'] !== 'new') {
                $module->setStatus($callId, $sample['status']);
            }
            // Keep the sample timestamps honest for the report.
            DB::table('tamasyar_calls')->where('id', $callId)->update([
                'called_at' => $calledAt,
                'last_called_at' => $calledAt,
            ]);
        }
    }
}
