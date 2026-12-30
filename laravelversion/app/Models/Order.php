<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Order extends Model
{
    public const STAGES = ['new', 'review', 'confirmed', 'preparing', 'ready', 'shipped', 'delivered', 'cancelled', 'returned'];

    public const OPEN_STAGES = ['new', 'review', 'confirmed', 'preparing', 'ready', 'shipped'];

    public static function stageLabels(): array
    {
        $labels = [];
        foreach (self::STAGES as $stage) {
            $labels[$stage] = __('shop.stages.'.$stage);
        }

        return $labels;
    }

    public static function stageLabel(?string $stage): string
    {
        return $stage !== null && in_array($stage, self::STAGES, true) ? __('shop.stages.'.$stage) : (string) $stage;
    }

    public static function defaultNextAction(?string $stage): string
    {
        return $stage !== null ? (string) __('shop.next_actions.'.$stage) : '';
    }

    public static function followUps(int $shop)
    {
        return static::ledger($shop)
            ->selectSub(DB::table('payments')->selectRaw('count(*)')->whereColumn('order_id', 'orders.id')->where('shop_id', $shop)->where('status', 'pending_review'), 'pending_count')
            ->where(function ($query) {
                $query->where('balance', '<', 0)->orWhere('pending_count', '>', 0)
                    ->orWhere(function ($active) {
                        $active->whereNotIn('stage', ['delivered', 'cancelled', 'returned'])->whereDate('due_at', '<=', today());
                    })->orWhere(function ($delivered) {
                        $delivered->where('stage', 'delivered')->where('balance', '>', 0);
                    });
            })->orderByDesc('pending_count')->orderBy('due_at');
    }

    /** Open orders whose follow-up date has already passed. */
    public static function overdue(int $shop)
    {
        return static::ledger($shop)
            ->whereIn('stage', self::OPEN_STAGES)
            ->whereNotNull('due_at')
            ->whereDate('due_at', '<', today())
            ->orderBy('due_at')->orderBy('id');
    }

    public static function ledger(int $shop)
    {
        return self::query()->where('shop_id', $shop)->select('orders.*')->selectRaw("CASE WHEN stage IN ('cancelled','returned') THEN 0 ELSE amount+shipping_fee END - COALESCE((SELECT SUM(CASE status WHEN 'approved' THEN amount WHEN 'refunded' THEN -amount ELSE 0 END) FROM payments WHERE order_id=orders.id AND payments.shop_id=orders.shop_id),0) AS balance");
    }
}
