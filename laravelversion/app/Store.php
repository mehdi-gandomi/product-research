<?php

namespace App;

use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class Store
{
    public function __construct(public readonly int $shop) {}

    public function rows(string $table)
    {
        return DB::table($table)->where('shop_id', $this->shop);
    }

    public function add(string $table, array $values): int
    {
        return DB::table($table)->insertGetId(['shop_id' => $this->shop] + $values);
    }

    public function check(bool $ok, string $message): void
    {
        if (! $ok) {
            throw ValidationException::withMessages(['store' => $message]);
        }
    }

    public function apply(string $action, array $input): int
    {
        return DB::transaction(function () use ($action, $input) {
            $rules = ['id' => 'required|integer|min:1'];
            $money = 'required|integer|min:1|max:999999999999';
            $fields = match ($action) {
                'product' => ['name' => 'required|string|max:150', 'price' => $money, 'stock' => 'required|integer|min:0', 'sku' => 'nullable|string|max:80'],
                'capacity' => ['stage' => 'required|string|max:60', 'day' => 'required|date_format:Y-m-d', 'capacity' => 'required|integer|min:0'],
                'conversation' => ['customer_name' => 'required|string|max:120', 'channel_kind' => 'required|string|max:60', 'last_message' => 'required|string|max:5000'],
                'assign' => $rules + ['owner_user_id' => 'required|integer', 'next_action' => 'required|string|max:160', 'status' => 'required|in:open,closed'],
                'variant' => ['product_id' => 'required|integer', 'label' => 'required|string|max:80', 'price' => $money, 'stock' => 'required|integer|min:0|max:1000000'],
                'return' => $rules + ['reason' => 'required|string|max:400'],
                'order' => ['items' => 'sometimes|array|min:1|max:40', 'items.*' => 'array:product_id,variant_id,qty', 'items.*.product_id' => 'required|integer|min:1', 'items.*.variant_id' => 'nullable|integer|min:1', 'items.*.qty' => 'required|integer|min:1|max:100000', 'discount' => 'nullable|integer|min:0|max:999999999999', 'title' => 'required|string|max:255', 'amount' => $money, 'shipping_fee' => 'nullable|integer|min:0|max:999999999', 'mobile' => 'nullable|regex:/^09[0-9]{9}$/', 'name' => 'nullable|string|max:120', 'channel_kind' => 'required|string|max:60', 'source_text' => 'nullable|string|max:10000', 'source_url' => 'nullable|url:http,https|max:1024', 'product_id' => 'nullable|integer', 'qty' => 'required|integer|min:1|max:100000', 'conversation_id' => 'nullable|integer', 'due_at' => 'nullable|date_format:Y-m-d', 'next_action' => 'nullable|string|max:160', 'slot' => 'nullable|integer', 'external_id' => 'required|string|max:100'],
                'stage' => $rules + ['stage' => ['required', Rule::in(array_diff(Order::STAGES, ['returned']))], 'next_action' => 'nullable|string|max:160', 'due_at' => 'nullable|date_format:Y-m-d', 'tracking_code' => 'nullable|string|max:120'],
                'payment','refund' => $rules + ['amount' => $money, 'receipt_hash' => 'nullable|string|max:150', 'idempotency_key' => 'required|uuid'],
                'renew' => $rules,
                'review' => $rules + ['decision' => 'required|in:approved,rejected'],
                'revise' => $rules + ['title' => 'required|string|max:255', 'amount' => $money],
                'confirm' => $rules + ['version' => 'required|integer'],
                default => abort(404)
            };
            if (isset($input['mobile']) && is_string($input['mobile'])) {
                $input['mobile'] = strtr($input['mobile'], array_flip(array_combine(range(0, 9), preg_split('//u', '۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY))));
            }
            $data = validator($input, $fields)->validate();
            if (isset($data['channel_kind'])) {
                $data['channel_kind'] = strtr(trim($data['channel_kind']), ['اینستاگرام' => 'instagram', 'تلگرام' => 'telegram', 'واتساپ' => 'whatsapp', 'بله' => 'bale', 'ایتا' => 'eitaa', 'سایت' => 'website', 'حضوری' => 'phone', 'روبیکا' => 'rubika']);
            }
            $id = $data['id'] ?? 0;
            unset($data['id']);
            $this->rows('reservations')->where('status', 'active')->whereRaw('datetime(expires_at)<=datetime(?)', [now()])->update(['status' => 'expired']);
            switch ($action) {
                case 'product': case 'conversation':
                    $id = $this->add($action === 'product' ? 'products' : 'conversations', $data);
                    break;
                case 'variant':
                    $product = $this->rows('products')->find($data['product_id']) ?? abort(404);
                    $this->check(! $this->rows('product_variants')->where('product_id', $product->id)->where('label', $data['label'])->exists(), __('shop.errors.variant_exists'));
                    $id = $this->add('product_variants', $data);
                    break;
                case 'return':
                    $this->receiveReturn($id, $data['reason']);
                    break;
                case 'capacity':
                    $used = $this->rows('reservations')->where('stage', $data['stage'].'@'.$data['day'])->whereIn('status', ['active', 'consumed'])->count();
                    $this->check($data['capacity'] >= $used, __('shop.errors.capacity_below_reserved'));
                    $this->rows('capacity_slots')->updateOrInsert(['shop_id' => $this->shop, 'stage' => $data['stage'], 'day' => $data['day']], ['capacity' => $data['capacity']]);
                    break;
                case 'assign':
                    $this->rows('users')->find($data['owner_user_id']) ?? abort(404);
                    $this->rows('conversations')->find($id) ?? abort(404);
                    $this->rows('conversations')->where('id', $id)->update($data + ['unread' => 0, 'automation_paused' => 1]);
                    break;
                case 'order':
                    $id = $this->create($data);
                    break;
                case 'renew':
                    $order = Order::ledger($this->shop)->findOrFail($id);
                    $this->check(! in_array($order->stage, ['cancelled', 'delivered', 'returned']), __('shop.errors.order_closed'));
                    $expired = $this->rows('reservations')->where('order_id', $id)->where('status', 'expired')->get();
                    $this->check($expired->isNotEmpty(), __('shop.errors.no_expired_reservation'));
                    foreach ($expired as $reservation) {
                        if ($reservation->product_id) {
                            $this->checkStock($reservation->product_id, $reservation->qty, $reservation->variant_id);
                        }
                        if ($reservation->stage) {
                            $capacity = $this->rows('capacity_slots')->whereRaw("stage || '@' || day = ?", [$reservation->stage])->first();
                            $this->check($capacity !== null, __('shop.errors.slot_unavailable'));
                            $this->checkCapacity($capacity);
                        }
                        $this->rows('reservations')->where('id', $reservation->id)->update(['status' => 'active', 'expires_at' => now()->addHours(2)]);
                    }
                    break;
                case 'review':
                    $payment = $this->rows('payments')->find($id) ?? abort(404);
                    $this->check($payment->status === 'pending_review', __('shop.errors.receipt_reviewed'));
                    $id = $payment->order_id;
                    if ($data['decision'] === 'approved') {
                        $this->check(Order::ledger($this->shop)->findOrFail($id)->balance >= $payment->amount, __('shop.errors.amount_above_balance'));
                    }
                    $this->rows('payments')->where('id', $payment->id)->update(['status' => $data['decision']]);
                    break;
                default:
                    $order = Order::ledger($this->shop)->findOrFail($id);
                    if (in_array($action, ['refund', 'payment'])) {
                        if (! $this->recordPayment($order, $action, $data)) {
                            return $id;
                        }
                        break;
                    }
                    $this->check(! in_array($order->stage, ['cancelled', 'delivered', 'returned']), __('shop.errors.order_closed'));
                    $versions = $this->rows('order_versions')->where('order_id', $id);
                    if ($action === 'revise') {
                        $items = $this->rows('order_lines')->where('order_id', $id)->get();
                        if ($items->isNotEmpty()) {
                            $gross = $items->sum(fn ($line) => $line->unit_price * $line->qty);
                            $this->check($data['amount'] <= $gross, __('shop.errors.revise_above_items'));
                            $data['discount'] = $gross - $data['amount'];
                            $data['items'] = $items;
                        }
                        $data['shipping_fee'] = $order->shipping_fee;
                        $versions->where('status', 'pending')->update(['status' => 'superseded']);
                        $this->add('order_versions', ['order_id' => $id, 'version' => 1 + $this->rows('order_versions')->where('order_id', $id)->max('version'), 'snapshot' => json_encode($data)]);
                        break;
                    }
                    if ($action === 'confirm') {
                        $v = $versions->where('version', $data['version'])->where('status', 'pending')->first() ?? abort(404);
                        $this->rows('order_versions')->where('order_id', $id)->where('status', 'confirmed')->update(['status' => 'superseded']);
                        $this->rows('order_versions')->where('id', $v->id)->update(['status' => 'confirmed']);
                        $snapshot = json_decode($v->snapshot, true);
                        $data = ['current_version' => $v->version, 'title' => $snapshot['title'], 'amount' => $snapshot['amount'], 'discount' => $snapshot['discount'] ?? $order->discount];
                    } else {
                        $data = $this->transition($order, $data);
                    }
                    $this->rows('orders')->where('id', $id)->update($data + ['updated_at' => now()]);
            }
            $this->add('events', ['entity' => $action, 'entity_id' => $id, 'type' => $action, 'payload' => json_encode(['actor' => auth()->id(), 'decision' => $data['decision'] ?? null, 'amount' => $data['amount'] ?? null, 'stage' => $data['stage'] ?? null])]);

            return $id;
        }, 3);
    }

    private function recordPayment(Order $order, string $action, array $data): bool
    {
        $id = $order->id;
        $key = $data['idempotency_key'];
        $prior = $this->rows('payments')->where('idempotency_key', $key)->first();
        if ($prior) {
            $this->check($prior->order_id === $id && $prior->amount === (int) $data['amount'] && ($prior->status === 'refunded') === ($action === 'refund') && $prior->receipt_hash === ($data['receipt_hash'] ?? null), __('shop.errors.duplicate_request'));

            return false;
        }
        $refund = $action === 'refund';
        $paid = (in_array($order->stage, ['cancelled', 'returned']) ? 0 : $order->amount + $order->shipping_fee) - $order->balance;
        $this->check($data['amount'] <= ($refund ? $paid : $order->balance), __('shop.errors.amount_above_allowed'));
        if ($data['receipt_hash'] ?? null) {
            $this->check(! $this->rows('payments')->where('receipt_hash', $data['receipt_hash'])->where('status', '!=', 'rejected')->exists(), __('shop.errors.duplicate_receipt'));
        }
        $this->add('payments', $data + ['order_id' => $id, 'status' => $refund ? 'refunded' : 'pending_review']);

        return true;
    }

    private function transition(Order $order, array $data): array
    {
        $id = $order->id;
        $progress = Order::STAGES;
        $current = array_search($order->stage, $progress, true);
        $next = array_search($data['stage'], $progress, true);
        $this->check($current === false || $next >= $current, __('shop.errors.no_backwards'));
        $this->check($order->stage !== 'shipped' || $data['stage'] !== 'cancelled', __('shop.errors.shipped_cancel'));
        if (in_array($data['stage'], Order::OPEN_STAGES, true) && empty($data['next_action'])) {
            $data['next_action'] = $order->next_action ?: Order::defaultNextAction($data['stage']);
        }
        $res = $this->rows('reservations')->where('order_id', $id);
        if ($data['stage'] === 'cancelled') {
            $data['shipping_status'] = 'cancelled';
            $res->where('status', 'active')->update(['status' => 'released']);
        } else {
            $this->check(! (clone $res)->where('status', 'expired')->exists(), __('shop.errors.renew_first'));
            if (in_array($data['stage'], ['confirmed', 'preparing', 'ready', 'shipped', 'delivered'])) {
                (clone $res)->where('status', 'active')->update(['expires_at' => null]);
            }
            if ($data['stage'] === 'delivered') {
                foreach ($res->get() as $r) {
                    if ($r->product_id && $r->status === 'active') {
                        $this->rows('products')->where('id', $r->product_id)->decrement('stock', $r->qty);
                        if ($r->variant_id) {
                            $this->rows('product_variants')->where('id', $r->variant_id)->decrement('stock', $r->qty);
                        }
                    }
                }
                $res->update(['status' => 'consumed']);
            }
            if (in_array($data['stage'], ['shipped', 'delivered'])) {
                $data['shipping_status'] = $data['stage'];
            }
        }

        return $data;
    }

    private function create(array $data): int
    {
        $conversation = null;
        if ($data['conversation_id'] ?? null) {
            $conversation = $this->rows('conversations')->find($data['conversation_id']) ?? abort(404);
            $data['channel_kind'] = $conversation->channel_kind;
        }
        $prior = $this->rows('orders')->where('channel_kind', $data['channel_kind'])->where('external_id', $data['external_id'])->first();
        if ($prior) {
            $this->check($prior->title === $data['title'] && $prior->amount === (int) $data['amount'], __('shop.errors.external_id_mismatch'));

            $existing = $this->rows('order_lines')->where('order_id', $prior->id)->orderBy('id')->get(['product_id', 'variant_id', 'qty']);
            $requested = collect($data['items'] ?? [])->map(fn ($item) => ['product_id' => (int) $item['product_id'], 'variant_id' => isset($item['variant_id']) ? (int) $item['variant_id'] : null, 'qty' => (int) $item['qty']]);
            $this->check($existing->map(fn ($line) => (array) $line)->all() === $requested->values()->all() && $prior->shipping_fee === (int) ($data['shipping_fee'] ?? 0) && $prior->discount === (int) ($data['discount'] ?? 0), __('shop.errors.items_mismatch'));

            return $prior->id;
        }
        if ($conversation) {
            $c = $conversation;
            $this->check($c->status === 'open', __('shop.errors.conversation_closed'));
            $data['owner_user_id'] = $c->owner_user_id;
            $data['source_text'] = $c->last_message;
            $this->rows('conversations')->where('id', $c->id)->update(['status' => 'closed', 'unread' => 0]);
        }
        if ($data['mobile'] ?? null) {
            $customer = $this->rows('customers')->where('mobile', $data['mobile'])->first();
            $data['customer_id'] = $customer?->id ?? $this->add('customers', ['name' => $data['name'] ?? __('shop.messages.default_customer'), 'mobile' => $data['mobile']]);
        }
        if (auth()->user()?->shop_id === $this->shop && ! request()->is('hooks/*', 'buy/*')) {
            $data['owner_user_id'] ??= auth()->id();
        }
        $lines = $this->priceLines($data);
        $product = $data['product_id'] ?? null;
        $slot = $data['slot'] ?? null;
        $qty = $data['qty'];
        unset($data['name'],$data['mobile'],$data['product_id'],$data['qty'],$data['slot'],$data['items']);
        $data['discount'] ??= 0;
        $data['shipping_fee'] ??= 0;
        if (empty($data['next_action'])) {
            $data['next_action'] = Order::defaultNextAction('new');
        }
        $id = $this->add('orders', $data);
        $this->add('order_versions', ['order_id' => $id, 'version' => 1, 'snapshot' => json_encode($data + ['items' => $lines]), 'status' => 'confirmed']);
        $reservation = ['order_id' => $id, 'expires_at' => now()->addHours(2)];
        foreach ($lines as $line) {
            $this->checkStock($line['product_id'], $line['qty'], $line['variant_id']);
            $this->add('order_lines', $line + ['order_id' => $id]);
            $this->add('reservations', $reservation + array_intersect_key($line, array_flip(['product_id', 'variant_id', 'qty'])));
        }
        if ($product) {
            $this->checkStock($product, $qty);
            $this->add('reservations', $reservation + ['product_id' => $product, 'qty' => $qty]);
        }
        if ($slot) {
            $capacity = $this->rows('capacity_slots')->find($slot) ?? abort(404);
            $key = $this->checkCapacity($capacity);
            $this->add('reservations', $reservation + ['stage' => $key]);
        }

        return $id;
    }

    private function priceLines(array $data): array
    {
        $discount = (int) ($data['discount'] ?? 0);
        if (empty($data['items'])) {
            $this->check($discount === 0, __('shop.errors.discount_needs_items'));

            return [];
        }
        $this->check(empty($data['product_id']), __('shop.errors.product_once'));
        $total = 0;
        $lines = [];
        foreach ($data['items'] as $item) {
            $product = $this->rows('products')->where('active', 1)->find($item['product_id']) ?? abort(404);
            $variant = null;
            if ($item['variant_id'] ?? null) {
                $variant = $this->rows('product_variants')->where('product_id', $product->id)->find($item['variant_id']) ?? abort(404);
            }
            $price = $variant->price ?? $product->price;
            $this->check($price > 0 && $price <= 999999999999, __('shop.errors.invalid_price'));
            $total += $price * $item['qty'];
            $lines[] = ['product_id' => $product->id, 'variant_id' => $variant?->id, 'label' => $product->name.($variant ? ' · '.$variant->label : ''), 'unit_price' => $price, 'qty' => (int) $item['qty']];
        }
        $this->check($total > $discount && $total - $discount === (int) $data['amount'], __('shop.errors.price_changed'));

        return $lines;
    }

    private function receiveReturn(int $id, string $reason): void
    {
        $order = $this->rows('orders')->find($id) ?? abort(404);
        $this->check(in_array($order->stage, ['shipped', 'delivered']), __('shop.errors.return_only_shipped'));
        $reservations = $this->rows('reservations')->where('order_id', $id)->whereNotNull('product_id')->whereIn('status', ['active', 'consumed']);
        foreach ($reservations->get() as $row) {
            if ($row->status === 'consumed') {
                $this->rows('products')->where('id', $row->product_id)->increment('stock', $row->qty);
                if ($row->variant_id) {
                    $this->rows('product_variants')->where('id', $row->variant_id)->increment('stock', $row->qty);
                }
            }
        }
        $reservations->update(['status' => 'returned']);
        $this->rows('reservations')->where('order_id', $id)->where('status', 'active')->update(['status' => 'released']);
        $this->rows('orders')->where('id', $id)->update(['stage' => 'returned', 'shipping_status' => 'returned', 'return_reason' => $reason, 'updated_at' => now()]);
    }

    private function checkStock(int $product, int $qty, ?int $variantId = null): void
    {
        $item = $this->rows('products')->find($product) ?? abort(404);
        if ($variantId) {
            $variant = $this->rows('product_variants')->where('product_id', $product)->find($variantId) ?? abort(404);
            $heldVariant = $this->rows('reservations')->where('variant_id', $variantId)->where('status', 'active')->sum('qty');
            $this->check($variant->stock === null || $variant->stock >= $heldVariant + $qty, __('shop.errors.variant_stock', ['label' => $variant->label]));
        }
        $held = $this->rows('reservations')->where('product_id', $product)->where('status', 'active')->sum('qty');
        $this->check($item->stock === null || $item->stock >= $held + $qty, __('shop.errors.stock_insufficient'));
    }

    private function checkCapacity(object $capacity): string
    {
        $key = $capacity->stage.'@'.$capacity->day;
        $used = $this->rows('reservations')->where('stage', $key)->whereIn('status', ['active', 'consumed'])->count();
        $this->check($used < $capacity->capacity, __('shop.errors.capacity_full'));

        return $key;
    }
}
