<?php

namespace App;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * دایرکت‌یار پوشاک (Direct Yar): Instagram comment keyword («قیمت» …) opens a
 * private DM with the catalog price and the real available size/color
 * variants; the DM flow picks a variant, checks real stock, and registers
 * the order in the Sefaresh Yar queue with reservation and deposit/balance.
 *
 * Rules that never bend:
 * - price and stock are only ever read from the catalog (products /
 *   product_variants minus active reservations), never invented;
 * - the module is off per shop until enabled, and while off the previous
 *   Instagram webhook behaviour (keyword private reply, «قیمت کدکالا» /
 *   «سفارش کدکالا») is exactly as before — Direct Yar rules are stored with
 *   kind='directyar' so the old path never sees them;
 * - Meta's 24-hour messaging window is honoured: outside it nothing is sent
 *   and the conversation is handed to a human (comment private replies keep
 *   Meta's 7-day exception); a per-shop send rate cap applies on top;
 * - the follow gate is optional (per rule or per shop) and only ever asks —
 *   live follow verification needs the shop's own Meta professional account;
 * - duplicate webhook deliveries never create a second reply or order.
 */
class DirectYar
{
    public const MODULE_KEY = 'module.directyar';

    public const HUMAN_KEYWORDS = ['اپراتور', 'انسان', 'پشتیبانی', 'operator', 'human'];

    public function __construct(public readonly Store $store) {}

    public function enabled(): bool
    {
        return $this->setting(self::MODULE_KEY) === '1';
    }

    public function setEnabled(bool $enabled): void
    {
        $this->putSetting(self::MODULE_KEY, $enabled ? '1' : '0');
    }

    public function followGate(): bool
    {
        return $this->setting('directyar.follow_gate') === '1';
    }

    /** Max automatic sends per minute for the whole shop. */
    public function ratePerMinute(): int
    {
        return max(1, min(600, (int) ($this->setting('directyar.rate_per_min') ?: 20)));
    }

    public function depositPercent(): int
    {
        $value = $this->setting('directyar.deposit_percent');

        return $value === null ? 30 : max(0, min(100, (int) $value));
    }

    public function saveSettings(bool $followGate, int $ratePerMinute, int $depositPercent): void
    {
        $this->store->check($ratePerMinute >= 1 && $ratePerMinute <= 600, __('shop.direct.error_rate'));
        $this->store->check($depositPercent >= 0 && $depositPercent <= 100, __('shop.direct.error_deposit'));
        $this->putSetting('directyar.follow_gate', $followGate ? '1' : '0');
        $this->putSetting('directyar.rate_per_min', (string) $ratePerMinute);
        $this->putSetting('directyar.deposit_percent', (string) $depositPercent);
    }

    private function setting(string $key): ?string
    {
        return $this->store->rows('settings')->where('key', $key)->value('value');
    }

    private function putSetting(string $key, string $value): void
    {
        DB::table('settings')->updateOrInsert(
            ['shop_id' => $this->store->shop, 'key' => $key],
            ['value' => $value]
        );
    }

    // ---- Rules -------------------------------------------------------------

    /**
     * A Direct Yar rule: one or more comment keywords bound to one catalog
     * product, optionally only on one post (media_id).
     *
     * @param  array<int, string>  $keywords
     */
    public function createRule(string $name, array $keywords, int $productId, ?string $mediaId = null, string $matchType = 'contains', bool $followGate = false): int
    {
        $keywords = collect($keywords)
            ->map(fn ($keyword) => trim((string) $keyword))
            ->filter(fn ($keyword) => $keyword !== '' && mb_strlen($keyword) <= 60)
            ->unique()->values();
        $this->store->check(trim($name) !== '' && mb_strlen($name) <= 60, __('shop.direct.error_rule_name'));
        $this->store->check($keywords->isNotEmpty(), __('shop.direct.error_keywords'));
        $this->store->check(in_array($matchType, ['exact', 'contains'], true), __('shop.direct.error_match_type'));
        $this->store->check($mediaId === null || preg_match('/^\d{1,32}$/D', $mediaId) === 1, __('shop.direct.error_media'));
        $product = $this->store->rows('products')->where('active', 1)->find($productId);
        $this->store->check($product !== null, __('shop.direct.error_product'));

        return $this->store->add('ig_rules', [
            'kind' => 'directyar',
            'name' => trim($name),
            'keyword' => $keywords->implode(','),
            'match_type' => $matchType,
            'media_id' => (string) $mediaId,
            'reply_text' => '',
            'follow_gate' => $followGate ? 1 : 0,
            'active' => 1,
            'product_id' => $product->id,
        ]);
    }

    public function setRuleActive(int $ruleId, bool $active): void
    {
        $rule = $this->store->rows('ig_rules')->where('kind', 'directyar')->find($ruleId) ?? abort(404);
        $this->store->rows('ig_rules')->where('id', $rule->id)->update(['active' => $active ? 1 : 0]);
    }

    public function rules(): Collection
    {
        return $this->store->rows('ig_rules')->where('kind', 'directyar')->latest('id')->get();
    }

    /** First active rule (newest first) whose keyword matches and whose post matches. */
    public function matchRule(string $text, ?string $mediaId = null): ?object
    {
        $normalized = PersianText::normalize($text);
        if ($normalized === '') {
            return null;
        }
        foreach ($this->rules()->where('active', 1) as $rule) {
            if ($rule->media_id && $mediaId !== null && (string) $rule->media_id !== (string) $mediaId) {
                continue;
            }
            if ($rule->media_id && $mediaId === null) {
                continue;
            }
            foreach (explode(',', (string) $rule->keyword) as $keyword) {
                $needle = PersianText::normalize($keyword);
                if ($needle === '') {
                    continue;
                }
                $hit = $rule->match_type === 'exact'
                    ? $normalized === $needle
                    : ($normalized === $needle || str_contains(' '.$normalized.' ', ' '.$needle.' ') || str_contains($normalized, $needle));
                if ($hit) {
                    return $rule;
                }
            }
        }

        return null;
    }

    // ---- Catalog (price/stock only ever from here) -------------------------

    /** Available = stock minus active reservations; null stock = untracked. */
    public function availableFor(object $product, ?object $variant = null): ?int
    {
        $productAvailable = $product->stock === null ? null : max(0, (int) $product->stock - (int) $this->store->rows('reservations')
            ->where('product_id', $product->id)->where('status', 'active')->sum('qty'));
        if ($variant === null) {
            return $productAvailable;
        }
        $variantAvailable = $variant->stock === null ? null : max(0, (int) $variant->stock - (int) $this->store->rows('reservations')
            ->where('variant_id', $variant->id)->where('status', 'active')->sum('qty'));
        if ($productAvailable === null) {
            return $variantAvailable;
        }
        if ($variantAvailable === null) {
            return $productAvailable;
        }

        return min($productAvailable, $variantAvailable);
    }

    /**
     * Every variant of the product with its catalog price and real
     * availability (sold-out ones stay listed, marked unavailable).
     *
     * @return Collection<int, array{variant:object, price:int, available:?int}>
     */
    public function variantOptions(object $product): Collection
    {
        return $this->store->rows('product_variants')->where('product_id', $product->id)
            ->orderBy('id')->get()
            ->map(fn ($variant) => [
                'variant' => $variant,
                'price' => (int) ($variant->price ?? $product->price),
                'available' => $this->availableFor($product, $variant),
            ]);
    }

    /** The private-DM text: catalog price + size/color options, numbered. */
    public function catalogReply(object $product): array
    {
        $options = $this->variantOptions($product);
        if ($options->isEmpty()) {
            $available = $this->availableFor($product);
            $reply = __('shop.direct.reply_product', [
                'name' => $product->name,
                'price' => PersianText::faDigits(number_format((int) $product->price)),
                'stock' => $available === null
                    ? __('shop.direct.stock_unknown')
                    : PersianText::faDigits(number_format($available)),
            ]);
            $buttons = $available === 0 ? [] : [[
                'title' => __('shop.direct.button_order'),
                'payload' => 'directyar:confirm',
            ]];

            return ['reply' => $reply, 'options' => $buttons, 'variants' => $options];
        }
        $lines = $options->values()->map(function ($option, $index) {
            $available = $option['available'];

            return __('shop.direct.variant_line', [
                'number' => PersianText::faDigits($index + 1),
                'label' => $option['variant']->label,
                'price' => PersianText::faDigits(number_format($option['price'])),
                'stock' => $available === null
                    ? __('shop.direct.stock_unknown')
                    : ($available > 0
                        ? __('shop.direct.stock_available', ['count' => PersianText::faDigits(number_format($available))])
                        : __('shop.direct.stock_out')),
            ]);
        })->implode("\n");
        $reply = __('shop.direct.reply_variants', ['name' => $product->name, 'options' => $lines]);
        $buttons = $options->filter(fn ($option) => $option['available'] !== 0)
            ->take(10)
            ->map(fn ($option) => [
                'title' => mb_substr($option['variant']->label, 0, 20),
                'payload' => 'directyar:variant:'.$option['variant']->id,
            ])->values()->all();

        return ['reply' => $reply, 'options' => $buttons, 'variants' => $options];
    }

    public function depositFor(int $amount): array
    {
        $deposit = (int) ceil($amount * $this->depositPercent() / 100);

        return ['deposit' => $deposit, 'balance' => $amount - $deposit];
    }

    // ---- Flow --------------------------------------------------------------

    /**
     * A comment matched (or not) a Direct Yar rule. Returns the private-DM
     * reply to send, or reply=null when nothing may be sent (no rule,
     * duplicate, outside Meta's window, rate cap, human handoff).
     *
     * @return array{status:string, reply:?string, options:array, session_id:?int, order_id:?int}
     */
    public function handleComment(int $conversationId, string $text, string $commentId, ?string $mediaId = null, ?bool $following = null, bool $simulated = false, ?\DateTimeInterface $commentAt = null, bool $forceFollowGate = false): array
    {
        $chat = $this->conversation($conversationId);
        if (! $this->enabled() || $chat->automation_paused) {
            return $this->result($chat->automation_paused ? 'paused' : 'module_off');
        }
        $rule = $this->matchRule($text, $mediaId);
        if ($rule === null || ! $rule->product_id) {
            return $this->result('no_rule');
        }
        $product = $this->store->rows('products')->where('active', 1)->find($rule->product_id);
        if ($product === null) {
            return $this->result('no_product');
        }
        if (! $this->recordEvent('comment', $rule, $conversationId, $mediaId, 'comment:'.$commentId, $simulated)) {
            return $this->result('duplicate');
        }
        $sessionId = $this->startSession($conversationId, $rule, $product, $mediaId, $simulated);
        $gate = $forceFollowGate || $rule->follow_gate || $this->followGate();
        if ($gate && $following !== true) {
            $this->setStep($sessionId, 'await_follow');
            $this->recordEvent('follow_gate', $rule, $conversationId, $mediaId, null, $simulated);

            return $this->send($chat, $rule, $sessionId, __('shop.direct.reply_follow_gate'), [
                ['title' => __('shop.direct.button_followed'), 'payload' => 'directyar:followed'],
            ], 'comment', $commentAt, $simulated);
        }

        return $this->offerVariants($chat, $rule, $sessionId, $product, 'comment', $commentAt, $simulated);
    }

    /**
     * A DM inside (or starting) the flow. Returns null when Direct Yar does
     * not handle the message, so the previous commands keep working.
     *
     * @return array{status:string, reply:?string, options:array, session_id:?int, order_id:?int}|null
     */
    public function handleDm(int $conversationId, string $text, ?string $payload = null, ?bool $following = null, bool $simulated = false, ?\DateTimeInterface $messageAt = null, ?string $messageId = null): ?array
    {
        if (! $this->enabled()) {
            return null;
        }
        $chat = $this->conversation($conversationId);
        if ($chat->automation_paused) {
            return $this->result('paused');
        }
        $session = $this->activeSession($conversationId);
        $normalized = PersianText::normalize($text);
        $wantsHuman = collect(self::HUMAN_KEYWORDS)
            ->contains(fn ($keyword) => str_contains($normalized, PersianText::normalize($keyword)));
        if ($session === null && ! $wantsHuman) {
            // A DM keyword («قیمت») or a catalog product name starts the flow
            // even without a comment; anything else falls through untouched.
            $rule = $this->matchRule($text);
            $product = $rule?->product_id
                ? $this->store->rows('products')->where('active', 1)->find($rule->product_id)
                : $this->productByName($normalized);
            if ($product === null) {
                return null;
            }
            $this->touchCustomer($conversationId, $messageAt);
            $chat = $this->conversation($conversationId);
            $sessionId = $this->startSession($conversationId, $rule, $product, null, $simulated);
            $gate = ($rule?->follow_gate || $this->followGate()) && $following !== true;
            if ($gate) {
                $this->setStep($sessionId, 'await_follow');
                $this->recordEvent('follow_gate', $rule, $conversationId, null, null, $simulated);

                return $this->send($chat, $rule, $sessionId, __('shop.direct.reply_follow_gate'), [
                    ['title' => __('shop.direct.button_followed'), 'payload' => 'directyar:followed'],
                ], 'dm', null, $simulated);
            }

            return $this->offerVariants($chat, $rule, $sessionId, $product, 'dm', null, $simulated);
        }
        if ($messageId !== null && $this->store->rows('direct_events')
            ->where('external_key', 'dm:'.$messageId)->exists()) {
            return $this->result('duplicate', $session?->id, $session?->order_id);
        }
        // Meta's 24-hour window: a reply to a message older than that may not
        // be sent at all — hand the conversation to a human instead.
        if ($messageAt !== null && $messageAt < now()->subHours(24)) {
            $this->handToHuman($conversationId, $session, 'blocked_window', $simulated);

            return $this->result('blocked_window', $session?->id, $session?->order_id);
        }
        $this->touchCustomer($conversationId, $messageAt);
        $chat = $this->conversation($conversationId);
        if ($wantsHuman) {
            $reply = __('shop.direct.reply_human');
            $sent = $this->send($chat, $this->ruleOf($session), $session?->id, $reply, [], 'dm', null, $simulated);
            $this->handToHuman($conversationId, $session, 'human', $simulated);

            return $sent['reply'] === null
                ? $this->result($sent['status'], $session?->id, $session?->order_id)
                : $this->result('human', $session?->id, $session?->order_id, $reply);
        }
        if ($session === null) {
            return null;
        }
        $rule = $this->ruleOf($session);
        $product = $this->store->rows('products')->where('active', 1)->find($session->product_id);
        if ($product === null) {
            $this->handToHuman($conversationId, $session, 'human', $simulated);

            return $this->result('human', $session->id, $session->order_id);
        }
        if ($session->step === 'await_follow') {
            $followed = $payload === 'directyar:followed' || $following === true
                || str_contains($normalized, PersianText::normalize(__('shop.direct.button_followed')))
                || str_contains($normalized, 'فالو کردم');
            if (! $followed) {
                return $this->send($chat, $rule, $session->id, __('shop.direct.reply_follow_gate'), [
                    ['title' => __('shop.direct.button_followed'), 'payload' => 'directyar:followed'],
                ], 'dm', null, $simulated);
            }
            if ($following !== null) {
                $this->store->rows('conversations')->where('id', $conversationId)
                    ->update(['ig_following' => $following ? 1 : 0]);
            }

            return $this->offerVariants($chat, $rule, $session->id, $product, 'dm', null, $simulated);
        }
        if ($session->step === 'choose_variant') {
            return $this->chooseVariant($chat, $rule, $session, $product, $text, $payload, $simulated);
        }
        if ($session->step === 'confirm') {
            return $this->confirmOrder($chat, $rule, $session, $product, $normalized, $payload, $simulated);
        }

        return null;
    }

    /**
     * A bot-initiated DM (follow-up) outside a fresh customer message:
     * allowed only inside Meta's 24-hour window and under the rate cap.
     */
    public function attemptFollowUp(int $conversationId, string $text, bool $simulated = false): array
    {
        $chat = $this->conversation($conversationId);
        $session = $this->activeSession($conversationId);
        if (! $this->enabled() || $chat->automation_paused) {
            return $this->result($chat->automation_paused ? 'paused' : 'module_off', $session?->id);
        }
        $last = $chat->last_customer_at ? Carbon::parse($chat->last_customer_at) : null;
        if ($last === null || $last < now()->subHours(24)) {
            $this->handToHuman($conversationId, $session, 'blocked_window', $simulated);

            return $this->result('blocked_window', $session?->id, $session?->order_id);
        }

        return $this->send($chat, $this->ruleOf($session), $session?->id, $text, [], 'dm', null, $simulated);
    }

    private function offerVariants(object $chat, ?object $rule, int $sessionId, object $product, string $kind, ?\DateTimeInterface $eventAt, bool $simulated): array
    {
        $catalog = $this->catalogReply($product);
        $hasVariants = $catalog['variants']->isNotEmpty();
        $anyAvailable = $hasVariants
            ? $catalog['variants']->contains(fn ($option) => $option['available'] !== 0)
            : $this->availableFor($product) !== 0;
        $this->setStep($sessionId, $hasVariants ? 'choose_variant' : 'confirm');
        if (! $anyAvailable) {
            $this->recordEvent('unavailable', $rule, $chat->id, null, null, $simulated);
        }
        $reply = $anyAvailable ? $catalog['reply'] : $catalog['reply']."\n".__('shop.direct.reply_all_out');

        return $this->send($chat, $rule, $sessionId, $reply, $catalog['options'], $kind, $eventAt, $simulated);
    }

    private function chooseVariant(object $chat, ?object $rule, object $session, object $product, string $text, ?string $payload, bool $simulated): array
    {
        $options = $this->variantOptions($product)->values();
        $chosen = null;
        if ($payload !== null && preg_match('/^directyar:variant:(\d+)$/D', $payload, $match)) {
            $chosen = $options->first(fn ($option) => $option['variant']->id === (int) $match[1]);
        }
        $normalized = PersianText::normalize($text);
        if ($chosen === null && preg_match('/^\d+$/', $normalized)) {
            $chosen = $options->get((int) $normalized - 1);
        }
        if ($chosen === null) {
            $matches = $options->filter(fn ($option) => $normalized !== ''
                && str_contains($normalized, PersianText::normalize($option['variant']->label)));
            if ($matches->count() === 1) {
                $chosen = $matches->first();
            }
        }
        if ($chosen === null) {
            $catalog = $this->catalogReply($product);

            return $this->send($chat, $rule, $session->id,
                __('shop.direct.reply_choose_variant')."\n".$catalog['reply'],
                $catalog['options'], 'dm', null, $simulated);
        }
        if ($chosen['available'] === 0) {
            $this->recordEvent('unavailable', $rule, $chat->id, $session->media_id, null, $simulated);
            $catalog = $this->catalogReply($product);

            return $this->send($chat, $rule, $session->id,
                __('shop.direct.reply_variant_out', ['label' => $chosen['variant']->label])."\n".$catalog['reply'],
                $catalog['options'], 'dm', null, $simulated);
        }
        $this->store->rows('direct_sessions')->where('id', $session->id)
            ->update(['variant_id' => $chosen['variant']->id, 'updated_at' => now()]);
        $this->setStep($session->id, 'confirm');
        $money = $this->depositFor($chosen['price']);

        return $this->send($chat, $rule, $session->id, __('shop.direct.reply_confirm', [
            'name' => $product->name,
            'label' => $chosen['variant']->label,
            'price' => PersianText::faDigits(number_format($chosen['price'])),
            'deposit' => PersianText::faDigits(number_format($money['deposit'])),
            'balance' => PersianText::faDigits(number_format($money['balance'])),
        ]), [
            ['title' => __('shop.direct.button_confirm'), 'payload' => 'directyar:confirm'],
            ['title' => __('shop.direct.button_cancel'), 'payload' => 'directyar:cancel'],
        ], 'dm', null, $simulated);
    }

    private function confirmOrder(object $chat, ?object $rule, object $session, object $product, string $normalized, ?string $payload, bool $simulated): array
    {
        if ($session->order_id) {
            return $this->result('ordered', $session->id, (int) $session->order_id);
        }
        $cancel = $payload === 'directyar:cancel'
            || in_array($normalized, ['لغو', 'نه', 'cancel'], true);
        if ($cancel) {
            $this->setStep($session->id, 'cancelled');

            return $this->send($chat, $rule, $session->id, __('shop.direct.reply_cancelled'), [], 'dm', null, $simulated);
        }
        $confirm = $payload === 'directyar:confirm'
            || collect(['تایید', 'تأیید', 'ثبت', 'سفارش', 'بله', 'confirm', 'order'])
                ->contains(fn ($word) => str_contains($normalized, PersianText::normalize($word)));
        if (! $confirm) {
            return $this->send($chat, $rule, $session->id, __('shop.direct.reply_confirm_hint'), [
                ['title' => __('shop.direct.button_confirm'), 'payload' => 'directyar:confirm'],
                ['title' => __('shop.direct.button_cancel'), 'payload' => 'directyar:cancel'],
            ], 'dm', null, $simulated);
        }
        $variant = $session->variant_id
            ? $this->store->rows('product_variants')->where('product_id', $product->id)->find($session->variant_id)
            : null;
        if ($session->variant_id && $variant === null) {
            $this->handToHuman($chat->id, $session, 'human', $simulated);

            return $this->result('human', $session->id);
        }
        $price = (int) ($variant?->price ?? $product->price);
        if ($this->availableFor($product, $variant) === 0) {
            $this->recordEvent('unavailable', $rule, $chat->id, $session->media_id, null, $simulated);
            $this->setStep($session->id, 'choose_variant');
            $catalog = $this->catalogReply($product);

            return $this->send($chat, $rule, $session->id,
                __('shop.direct.reply_variant_out', ['label' => $variant?->label ?? $product->name])."\n".$catalog['reply'],
                $catalog['options'], 'dm', null, $simulated);
        }
        try {
            $orderId = $this->store->apply('order', [
                'external_id' => ($simulated ? 'directyar-sim:' : 'directyar:').$session->id,
                'channel_kind' => 'instagram',
                'conversation_id' => $chat->id,
                'title' => $product->name.($variant ? ' · '.$variant->label : ''),
                'amount' => $price,
                'qty' => 1,
                'items' => [['product_id' => $product->id, 'variant_id' => $variant?->id, 'qty' => 1]],
                'next_action' => __('shop.direct.next_action_deposit'),
                'source_text' => __('shop.direct.source_text', [
                    'rule' => $rule?->name ?? '—',
                    'media' => $session->media_id ?? '—',
                ]).($simulated ? ' · '.__('shop.direct.simulated') : ''),
            ]);
        } catch (ValidationException $error) {
            // Stock raced away between choice and confirm: back to choosing,
            // never an order the catalog cannot fulfil.
            $this->recordEvent('unavailable', $rule, $chat->id, $session->media_id, null, $simulated);
            $this->setStep($session->id, 'choose_variant');
            $catalog = $this->catalogReply($product);

            return $this->send($chat, $rule, $session->id,
                $error->getMessage()."\n".$catalog['reply'],
                $catalog['options'], 'dm', null, $simulated);
        }
        $this->store->rows('orders')->where('id', $orderId)->update([
            'source_text' => __('shop.direct.source_text', [
                'rule' => $rule?->name ?? '—',
                'media' => $session->media_id ?? '—',
            ]).($simulated ? ' · '.__('shop.direct.simulated') : ''),
        ]);
        $this->store->rows('direct_sessions')->where('id', $session->id)
            ->update(['order_id' => $orderId, 'updated_at' => now()]);
        $this->setStep($session->id, 'done');
        // Store::create closes the conversation; the deposit conversation
        // continues here, so reopen it (same as Estelam Yar conversion).
        $this->store->rows('conversations')->where('id', $chat->id)->update([
            'status' => 'open',
            'next_action' => __('shop.direct.next_action_deposit'),
            'updated_at' => now(),
        ]);
        $this->recordEvent('order', $rule, $chat->id, $session->media_id, 'order:'.$session->id, $simulated, $orderId);
        $money = $this->depositFor($price);

        return $this->send($this->conversation($chat->id), $rule, $session->id, __('shop.direct.reply_ordered', [
            'id' => PersianText::faDigits($orderId),
            'price' => PersianText::faDigits(number_format($price)),
            'deposit' => PersianText::faDigits(number_format($money['deposit'])),
            'balance' => PersianText::faDigits(number_format($money['balance'])),
        ]), [], 'dm', null, $simulated, $orderId);
    }

    /**
     * The one send gate: Meta window + per-shop rate cap. Blocked sends
     * return reply=null, record why, and hand the conversation to a human.
     */
    private function send(object $chat, ?object $rule, ?int $sessionId, string $reply, array $options, string $kind, ?\DateTimeInterface $eventAt, bool $simulated, ?int $orderId = null): array
    {
        $session = $sessionId ? $this->store->rows('direct_sessions')->find($sessionId) : null;
        if ($kind === 'comment' && $eventAt !== null && $eventAt < now()->subDays(7)) {
            $this->handToHuman($chat->id, $session, 'blocked_window', $simulated);

            return $this->result('blocked_window', $sessionId, $orderId);
        }
        if ($kind === 'dm' && ! $simulated) {
            $last = $chat->last_customer_at ? Carbon::parse($chat->last_customer_at) : null;
            if ($last === null || $last < now()->subHours(24)) {
                $this->handToHuman($chat->id, $session, 'blocked_window', $simulated);

                return $this->result('blocked_window', $sessionId, $orderId);
            }
        }
        if (! $simulated) {
            $recent = $this->store->rows('direct_events')->where('type', 'dm')
                ->where('simulated', 0)->where('created_at', '>=', now()->subMinute())->count();
            if ($recent >= $this->ratePerMinute()) {
                $this->handToHuman($chat->id, $session, 'rate_limited', $simulated);

                return $this->result('rate_limited', $sessionId, $orderId);
            }
        }
        $this->recordEvent('dm', $rule, $chat->id, $session?->media_id, null, $simulated, $orderId);
        $this->store->add('ig_message_log', [
            'conversation_id' => $chat->id,
            'direction' => 'out',
            'kind' => $kind === 'comment' ? 'private_reply' : 'text',
            'text' => $reply,
        ]);

        return $this->result($orderId ? 'ordered' : 'replied', $sessionId, $orderId, $reply, $options);
    }

    /** Stop the bot in this conversation and queue it for a human. */
    public function handToHuman(int $conversationId, ?object $session, string $reason, bool $simulated = false): void
    {
        $this->store->rows('conversations')->where('id', $conversationId)->update([
            'automation_paused' => 1,
            'status' => 'open',
            'unread' => 1,
            'next_action' => __('shop.direct.next_action_human'),
            'updated_at' => now(),
        ]);
        if ($session !== null && ! in_array($session->step, ['done', 'cancelled'], true)) {
            $this->setStep($session->id, 'human');
        }
        $this->recordEvent($reason === 'human' ? 'human' : $reason,
            $this->ruleOf($session), $conversationId, $session?->media_id, null, $simulated);
    }

    private function conversation(int $id): object
    {
        return $this->store->rows('conversations')->find($id) ?? abort(404);
    }

    private function touchCustomer(int $conversationId, ?\DateTimeInterface $messageAt): void
    {
        $this->store->rows('conversations')->where('id', $conversationId)->update([
            'last_customer_at' => $messageAt ?? now(),
            'updated_at' => now(),
        ]);
    }

    private function startSession(int $conversationId, ?object $rule, object $product, ?string $mediaId, bool $simulated): int
    {
        $this->store->rows('direct_sessions')->where('conversation_id', $conversationId)
            ->whereIn('step', ['await_follow', 'choose_variant', 'confirm'])
            ->update(['step' => 'cancelled', 'updated_at' => now()]);
        $sessionId = $this->store->add('direct_sessions', [
            'conversation_id' => $conversationId,
            'rule_id' => $rule?->id,
            'product_id' => $product->id,
            'media_id' => (string) $mediaId,
            'step' => 'choose_variant',
            'simulated' => $simulated ? 1 : 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->store->rows('conversations')->where('id', $conversationId)
            ->update(['ig_flow_step' => 'directyar:choose_variant', 'updated_at' => now()]);

        return $sessionId;
    }

    public function activeSession(int $conversationId): ?object
    {
        return $this->store->rows('direct_sessions')->where('conversation_id', $conversationId)
            ->whereIn('step', ['await_follow', 'choose_variant', 'confirm'])
            ->latest('id')->first();
    }

    private function setStep(int $sessionId, string $step): void
    {
        $this->store->rows('direct_sessions')->where('id', $sessionId)
            ->update(['step' => $step, 'updated_at' => now()]);
        $session = $this->store->rows('direct_sessions')->find($sessionId);
        if ($session) {
            $this->store->rows('conversations')->where('id', $session->conversation_id)
                ->update(['ig_flow_step' => 'directyar:'.$step, 'updated_at' => now()]);
        }
    }

    private function ruleOf(?object $session): ?object
    {
        return $session?->rule_id
            ? $this->store->rows('ig_rules')->find($session->rule_id)
            : null;
    }

    private function productByName(string $normalized): ?object
    {
        if ($normalized === '') {
            return null;
        }
        $matches = $this->store->rows('products')->where('active', 1)->get()
            ->filter(fn ($product) => str_contains($normalized, PersianText::normalize($product->name))
                || ($product->sku && str_contains($normalized, PersianText::normalize($product->sku))));

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /** Returns false when the external key was already recorded (duplicate). */
    private function recordEvent(string $type, ?object $rule, ?int $conversationId, ?string $mediaId, ?string $externalKey, bool $simulated, ?int $orderId = null): bool
    {
        if ($externalKey !== null && $this->store->rows('direct_events')
            ->where('external_key', $externalKey)->exists()) {
            return false;
        }
        $this->store->add('direct_events', [
            'rule_id' => $rule?->id,
            'conversation_id' => $conversationId,
            'order_id' => $orderId,
            'media_id' => (string) $mediaId,
            'type' => $type,
            'external_key' => $externalKey,
            'simulated' => $simulated ? 1 : 0,
            'created_at' => now(),
        ]);

        return true;
    }

    private function result(string $status, ?int $sessionId = null, ?int $orderId = null, ?string $reply = null, array $options = []): array
    {
        return [
            'status' => $status,
            'reply' => $reply,
            'options' => $options,
            'session_id' => $sessionId,
            'order_id' => $orderId,
        ];
    }

    // ---- Campaign stats ----------------------------------------------------

    /**
     * Real (non-simulated) campaign numbers: comments, DMs sent, orders and
     * conversion, broken down by rule and by post where the data exists.
     */
    public function campaignStats(): array
    {
        $events = $this->store->rows('direct_events')->where('simulated', 0);
        $count = fn (string $type) => (clone $events)->where('type', $type)->count();
        $comments = $count('comment');
        $orders = $count('order');
        $byRule = $this->rules()->map(function ($rule) use ($events) {
            $scoped = fn (string $type) => (clone $events)->where('rule_id', $rule->id)->where('type', $type)->count();
            $ruleComments = $scoped('comment');
            $ruleOrders = $scoped('order');

            return [
                'rule' => $rule,
                'comments' => $ruleComments,
                'dms' => $scoped('dm'),
                'orders' => $ruleOrders,
                'conversion' => $ruleComments > 0 ? round($ruleOrders * 100 / $ruleComments, 1) : null,
            ];
        })->values();
        $byMedia = (clone $events)->whereNotNull('media_id')
            ->selectRaw('media_id, type, count(*) as total')
            ->groupBy('media_id', 'type')->get()
            ->groupBy('media_id')
            ->map(function ($rows, $mediaId) {
                $totals = $rows->pluck('total', 'type');
                $mediaComments = (int) ($totals['comment'] ?? 0);
                $mediaOrders = (int) ($totals['order'] ?? 0);

                return [
                    'media_id' => (string) $mediaId,
                    'comments' => $mediaComments,
                    'dms' => (int) ($totals['dm'] ?? 0),
                    'orders' => $mediaOrders,
                    'conversion' => $mediaComments > 0 ? round($mediaOrders * 100 / $mediaComments, 1) : null,
                ];
            })->values();

        return [
            'comments' => $comments,
            'dms' => $count('dm'),
            'orders' => $orders,
            'humans' => $count('human') + $count('blocked_window') + $count('rate_limited'),
            'conversion' => $comments > 0 ? round($orders * 100 / $comments, 1) : null,
            'by_rule' => $byRule,
            'by_media' => $byMedia,
        ];
    }

    // ---- Simulator (panel proof without a real Meta account) ---------------

    /**
     * Run a ready scenario or free text against the real flow with a fake
     * customer. Nothing is sent to Meta; simulated events stay out of the
     * campaign stats. A simulated order is marked as such in its source.
     *
     * @return array{scenario:string, transcript:array<int, array{from:string, text:string}>, status:string, order_id:?int}
     */
    public function simulate(string $scenario, ?string $freeText = null): array
    {
        $this->store->check($this->enabled(), __('shop.direct.module_off_error'));
        $rule = $this->rules()->where('active', 1)->first(fn ($candidate) => $candidate->product_id);
        $this->store->check($rule !== null, __('shop.direct.simulator_no_rule'));
        $product = $this->store->rows('products')->where('active', 1)->find($rule->product_id);
        $this->store->check($product !== null, __('shop.direct.error_product'));
        $chatId = $this->simulatorConversation();
        $transcript = [];
        $customer = function (string $text) use (&$transcript) {
            $transcript[] = ['from' => 'customer', 'text' => $text];
        };
        $bot = function (array $result) use (&$transcript) {
            $transcript[] = $result['reply'] !== null
                ? ['from' => 'bot', 'text' => $result['reply']]
                : ['from' => 'system', 'text' => __('shop.direct.simulator_status_'.$result['status'])];

            return $result;
        };
        $keyword = trim(explode(',', (string) $rule->keyword)[0]) ?: 'قیمت';
        $comment = fn (?bool $following, bool $forceGate = false) => $this->handleComment(
            $chatId, $keyword, 'sim-'.Str::uuid(), $rule->media_id ?: 'sim-post',
            $following, simulated: true, forceFollowGate: $forceGate,
        );
        $dm = fn (string $text) => $this->handleDm($chatId, $text, simulated: true, messageId: 'sim-'.Str::uuid())
            ?? $this->result('no_rule');

        // Free text continues a live simulated flow; after a human handoff
        // or a blocked window the bot is stopped, so start fresh instead of
        // leaving the panel simulator dead.
        if ($scenario !== 'free_text'
            || $this->store->rows('conversations')->find($chatId)?->automation_paused) {
            $this->resetSimulator($chatId);
        }
        $result = match ($scenario) {
            'comment_price' => tap($comment(true), fn () => $customer(__('shop.direct.simulator_comment', ['keyword' => $keyword]))),
            'choose_variant' => $this->simulateChooseVariant($chatId, $product, $comment, $dm, $customer, $bot, $keyword),
            'unavailable' => $this->simulateUnavailable($product, $comment, $dm, $customer, $bot, $keyword),
            'follow_gate' => $this->simulateFollowGate($comment, $dm, $customer, $bot, $keyword),
            'human' => $this->simulateHuman($comment, $dm, $customer, $bot, $keyword),
            'window_expired' => $this->simulateWindowExpired($chatId, $comment, $customer, $bot, $keyword),
            'free_text' => tap($dm(trim((string) $freeText)), fn () => $customer(trim((string) $freeText))),
            default => throw ValidationException::withMessages(['scenario' => __('shop.direct.simulator_unknown')]),
        };
        if (in_array($scenario, ['comment_price', 'free_text'], true)) {
            // Customer line was recorded by tap after the call; put it first.
            $last = array_pop($transcript);
            array_unshift($transcript, $last);
            $bot($result);
        }

        return [
            'scenario' => $scenario,
            'transcript' => $transcript,
            'status' => $result['status'],
            'order_id' => $result['order_id'],
        ];
    }

    private function simulateChooseVariant(int $chatId, object $product, callable $comment, callable $dm, callable $customer, callable $bot, string $keyword): array
    {
        $customer(__('shop.direct.simulator_comment', ['keyword' => $keyword]));
        $bot($comment(true));
        $available = $this->variantOptions($product)->first(fn ($option) => $option['available'] !== 0);
        if ($available === null) {
            return $this->result('unavailable');
        }
        $customer($available['variant']->label);
        $bot($dm($available['variant']->label));
        $customer(__('shop.direct.button_confirm'));
        $result = $dm(__('shop.direct.button_confirm'));
        $bot($result);

        return $result;
    }

    private function simulateUnavailable(object $product, callable $comment, callable $dm, callable $customer, callable $bot, string $keyword): array
    {
        $customer(__('shop.direct.simulator_comment', ['keyword' => $keyword]));
        $bot($comment(true));
        $soldOut = $this->variantOptions($product)->first(fn ($option) => $option['available'] === 0);
        if ($soldOut === null) {
            $bot($this->result('unavailable'));

            return $this->result('unavailable');
        }
        $customer($soldOut['variant']->label);
        $result = $dm($soldOut['variant']->label);
        $bot($result);

        return $result;
    }

    private function simulateFollowGate(callable $comment, callable $dm, callable $customer, callable $bot, string $keyword): array
    {
        $customer(__('shop.direct.simulator_comment', ['keyword' => $keyword]));
        $bot($comment(false, true));
        $customer(__('shop.direct.button_followed'));
        $result = $dm(__('shop.direct.button_followed'));
        $bot($result);

        return $result;
    }

    private function simulateHuman(callable $comment, callable $dm, callable $customer, callable $bot, string $keyword): array
    {
        $customer(__('shop.direct.simulator_comment', ['keyword' => $keyword]));
        $bot($comment(true));
        $customer(__('shop.direct.simulator_human_text'));
        $result = $dm(__('shop.direct.simulator_human_text'));
        $bot($result);
        $customer(__('shop.direct.simulator_after_human'));
        $bot($dm(__('shop.direct.simulator_after_human')));

        return $result;
    }

    private function simulateWindowExpired(int $chatId, callable $comment, callable $customer, callable $bot, string $keyword): array
    {
        $customer(__('shop.direct.simulator_comment', ['keyword' => $keyword]));
        $bot($comment(true));
        $this->store->rows('conversations')->where('id', $chatId)
            ->update(['last_customer_at' => now()->subHours(25)]);
        $result = $this->attemptFollowUp($chatId, __('shop.direct.simulator_follow_up'), simulated: true);
        $bot($result);

        return $result;
    }

    private function simulatorConversation(): int
    {
        $chat = $this->store->rows('conversations')
            ->where('channel_kind', 'instagram')->where('external_id', 'simulator:directyar')->first();
        if ($chat) {
            return $chat->id;
        }

        return $this->store->add('conversations', [
            'channel_kind' => 'instagram',
            'external_id' => 'simulator:directyar',
            'customer_name' => __('shop.direct.simulator_customer'),
            'last_message' => '',
            'unread' => 0,
            'status' => 'open',
            'next_action' => __('shop.direct.simulator_customer'),
            'last_customer_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function resetSimulator(int $chatId): void
    {
        $this->store->rows('direct_sessions')->where('conversation_id', $chatId)
            ->whereIn('step', ['await_follow', 'choose_variant', 'confirm', 'human'])
            ->update(['step' => 'cancelled', 'updated_at' => now()]);
        $this->store->rows('conversations')->where('id', $chatId)->update([
            'automation_paused' => 0,
            'status' => 'open',
            'last_customer_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
