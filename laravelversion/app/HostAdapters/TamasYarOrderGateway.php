<?php

namespace App\HostAdapters;

use App\Modules\TamasYar\Contracts\OrderGateway;
use App\Store;

/**
 * Host adapter: a recovered Tamas Yar call becomes a normal Sefaresh
 * Yar phone order through the same Store path as every other order
 * (customer upsert, next action, event log). The link is two-way: the
 * module stores order_id on the call, the order carries
 * external_id "tamasyar-call-{id}" plus a source note naming the call.
 * Idempotent by that external id, like other channel orders.
 */
class TamasYarOrderGateway implements OrderGateway
{
    public function createOrderFromCall(int $shopId, object $call, array $input): int
    {
        $number = (string) $call->caller_number;

        return (new Store($shopId))->apply('order', [
            'title' => $input['title'] ?? __('tamasyar::tamasyar.order_title', ['number' => $number]),
            'amount' => (int) $input['amount'],
            'qty' => max(1, (int) ($input['qty'] ?? 1)),
            'channel_kind' => 'phone',
            'mobile' => preg_match('/^09[0-9]{9}$/D', $number) ? $number : null,
            'name' => $call->caller_name,
            'external_id' => 'tamasyar-call-'.$call->id,
            'source_text' => 'tamasyar_call:'.$call->id.' '.$number
                .(! empty($input['note']) ? ' — '.$input['note'] : ''),
        ]);
    }
}
