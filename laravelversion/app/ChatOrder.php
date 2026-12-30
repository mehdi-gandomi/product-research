<?php

namespace App;

use App\Models\Order;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Chat order API (سفارش از چت): the signed bridge a chat assistant such as
 * Dadban Sales will use later to drop a confirmed chat order into the
 * Sefaresh Yar queue. Nothing here talks to Dadban yet; this is only the
 * receiving side, built and tested on its own.
 *
 * Security contract (documented for the future caller in
 * docs/top5-sales-fa.md and the README):
 *  - POST /api/chat/orders/{shop} with a JSON body.
 *  - Header X-Chat-Order-Timestamp: unix seconds, accepted within
 *    ±5 minutes so a captured request cannot be replayed later.
 *  - Header X-Chat-Order-Signature: "sha256=" . hash_hmac('sha256',
 *    timestamp.'.'.rawBody, secret).
 *  - Header Idempotency-Key: one stable key per chat order. Re-sending
 *    the same key with the same payload returns the same order with
 *    duplicate=true and creates nothing new; the same key with a
 *    different payload is rejected.
 *  - The secret lives in the panel as an encrypted setting per shop;
 *    CHAT_ORDER_API_SECRET in .env is only a self-hosted fallback for
 *    the shop named by CHAT_ORDER_SHOP_ID. The value never appears in
 *    the repository, the panel HTML or any response.
 *
 * Prices are never taken from the caller: items name a product (by id
 * or sku, optionally a variant) and the amount is computed from the
 * shop catalog by the order core, which also reserves stock and sets
 * the next action. A caller-supplied amount that disagrees with the
 * catalog is rejected instead of trusted.
 */
class ChatOrder
{
    public const SETTING_KEY = 'chat_order.api';

    public const CHANNEL = 'dadban';

    public const TIMESTAMP_TOLERANCE = 300;

    public function __construct(public readonly Store $store) {}

    public function secret(): ?string
    {
        $cipher = $this->store->rows('settings')->where('key', self::SETTING_KEY)->value('value');
        if ($cipher !== null) {
            try {
                $settings = json_decode(Crypt::decryptString($cipher), true) ?: [];

                return ! empty($settings['secret']) ? (string) $settings['secret'] : null;
            } catch (DecryptException) {
                return null;
            }
        }
        if ($this->store->shop !== (int) config('services.chat_order.shop', 1)) {
            return null;
        }
        $secret = config('services.chat_order.secret');

        return ! empty($secret) ? (string) $secret : null;
    }

    public function configured(): bool
    {
        return $this->secret() !== null;
    }

    /** Save (or, with null, clear) the panel secret, encrypted at rest. */
    public function saveSecret(?string $secret): void
    {
        if ($secret === null || trim($secret) === '') {
            $this->store->rows('settings')->where('key', self::SETTING_KEY)->delete();

            return;
        }
        DB::table('settings')->updateOrInsert(
            ['shop_id' => $this->store->shop, 'key' => self::SETTING_KEY],
            ['value' => Crypt::encryptString(json_encode(['secret' => trim($secret)], JSON_THROW_ON_ERROR))]
        );
    }

    public static function signature(string $secret, string $timestamp, string $rawBody): string
    {
        return 'sha256='.hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);
    }

    public function verify(string $timestamp, string $signature, string $rawBody): bool
    {
        $secret = $this->secret();
        if ($secret === null || ! ctype_digit($timestamp)) {
            return false;
        }
        if (abs(now()->timestamp - (int) $timestamp) > self::TIMESTAMP_TOLERANCE) {
            return false;
        }

        return hash_equals(self::signature($secret, $timestamp, $rawBody), $signature);
    }

    /**
     * Create (or, for a repeated idempotency key, return) the queued
     * order. Returns the response payload for the caller.
     */
    public function create(array $payload, string $idempotencyKey): array
    {
        $data = validator($payload, [
            'items' => 'required|array|min:1|max:40',
            'items.*' => 'array:product_id,sku,variant_id,qty',
            'items.*.product_id' => 'nullable|integer|min:1',
            'items.*.sku' => 'nullable|string|max:80',
            'items.*.variant_id' => 'nullable|integer|min:1',
            'items.*.qty' => 'required|integer|min:1|max:100000',
            'customer_name' => 'nullable|string|max:120',
            'customer_mobile' => 'nullable|string|max:20',
            'title' => 'nullable|string|max:255',
            'amount' => 'nullable|integer|min:1|max:999999999999',
            'discount' => 'nullable|integer|min:0|max:999999999999',
            'shipping_fee' => 'nullable|integer|min:0|max:999999999',
            'next_action' => 'nullable|string|max:160',
            'due_at' => 'nullable|date_format:Y-m-d',
            'source_text' => 'nullable|string|max:10000',
        ])->validate();

        $items = [];
        $labels = [];
        $total = 0;
        foreach ($data['items'] as $item) {
            $product = null;
            if (! empty($item['product_id'])) {
                $product = $this->store->rows('products')->where('active', 1)->find($item['product_id']);
            } elseif (! empty($item['sku'])) {
                $product = $this->store->rows('products')->where('active', 1)->where('sku', $item['sku'])->first();
            }
            if ($product === null) {
                throw ValidationException::withMessages(['items' => __('shop.chat_order.unknown_product')]);
            }
            $variant = null;
            if (! empty($item['variant_id'])) {
                $variant = $this->store->rows('product_variants')->where('product_id', $product->id)->find($item['variant_id']);
                if ($variant === null) {
                    throw ValidationException::withMessages(['items' => __('shop.chat_order.unknown_variant')]);
                }
            }
            $price = $variant->price ?? $product->price;
            $total += $price * $item['qty'];
            $labels[] = $product->name.($variant ? ' · '.$variant->label : '').' × '.$item['qty'];
            $items[] = ['product_id' => $product->id, 'variant_id' => $variant?->id, 'qty' => (int) $item['qty']];
        }

        $discount = (int) ($data['discount'] ?? 0);
        $amount = $total - $discount;
        $this->store->check($amount > 0, __('shop.chat_order.invalid_amount'));
        if (isset($data['amount'])) {
            $this->store->check((int) $data['amount'] === $amount, __('shop.chat_order.amount_mismatch'));
        }

        $externalId = 'chat:'.$idempotencyKey;
        $duplicate = $this->store->rows('orders')
            ->where('channel_kind', self::CHANNEL)->where('external_id', $externalId)->exists();

        // The order core re-checks the duplicate payload, reserves stock
        // transactionally and fills the default next action.
        $orderId = $this->store->apply('order', [
            'items' => $items,
            'title' => $data['title'] ?? implode('، ', $labels),
            'amount' => $amount,
            'discount' => $discount,
            'shipping_fee' => (int) ($data['shipping_fee'] ?? 0),
            'name' => $data['customer_name'] ?? null,
            'mobile' => $data['customer_mobile'] ?? null,
            'channel_kind' => self::CHANNEL,
            'external_id' => $externalId,
            'qty' => array_sum(array_column($items, 'qty')),
            'next_action' => $data['next_action'] ?? null,
            'due_at' => $data['due_at'] ?? null,
            'source_text' => $data['source_text'] ?? null,
        ]);

        $order = Order::ledger($this->store->shop)->findOrFail($orderId);
        $reservation = $this->store->rows('reservations')->where('order_id', $orderId)
            ->where('status', 'active')->orderBy('expires_at')->first();

        return [
            'order_code' => 'SY-'.$this->store->shop.'-'.$orderId,
            'order_id' => $orderId,
            'stage' => $order->stage,
            'next_action' => $order->next_action,
            'amount' => (int) $order->amount,
            'shipping_fee' => (int) $order->shipping_fee,
            'balance' => (int) $order->balance,
            'reservation_expires_at' => $reservation?->expires_at,
            'duplicate' => $duplicate,
        ];
    }
}
