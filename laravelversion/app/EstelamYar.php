<?php

namespace App;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * استعلام‌یار (Estelam Yar): B2B price inquiry from supplier Excel lists,
 * converted into Sefaresh Yar orders.
 *
 * Rules that never bend:
 * - a price is only ever read from an imported/entered price list row,
 *   never invented; ambiguous or missing results go to a human;
 * - the module is off per shop until enabled, and while off every previous
 *   path (manual order, «قیمت کدکالا» / «سفارش کدکالا») behaves as before;
 * - updating a list price never changes an existing order: orders keep the
 *   unit price snapshot taken at conversion time.
 */
class EstelamYar
{
    public const MODULE_KEY = 'module.estelamyar';

    public function __construct(public readonly Store $store) {}

    public function enabled(): bool
    {
        return $this->store->rows('settings')->where('key', self::MODULE_KEY)->value('value') === '1';
    }

    public function setEnabled(bool $enabled): void
    {
        DB::table('settings')->updateOrInsert(
            ['shop_id' => $this->store->shop, 'key' => self::MODULE_KEY],
            ['value' => $enabled ? '1' : '0']
        );
    }

    public function createList(string $supplier, string $title): int
    {
        $data = validator(['supplier_name' => $supplier, 'title' => $title], [
            'supplier_name' => 'required|string|max:120',
            'title' => 'required|string|max:160',
        ])->validate();

        return $this->store->add('price_lists', $data + ['active' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function setListActive(int $listId, bool $active): void
    {
        DB::transaction(function () use ($listId, $active) {
            $list = $this->store->rows('price_lists')->find($listId) ?? abort(404);
            $this->store->rows('price_lists')->where('id', $list->id)
                ->update(['active' => $active ? 1 : 0, 'updated_at' => now()]);
            foreach ($this->store->rows('price_items')->where('price_list_id', $list->id)->get() as $item) {
                $this->syncProduct($item);
            }
        });
    }

    /**
     * Create or update one price row (by normalized code inside the list),
     * recording price history and syncing the linked catalog product used
     * for reservation. Returns the item row.
     */
    public function upsertItem(int $listId, array $row, string $source = 'manual'): object
    {
        return DB::transaction(function () use ($listId, $row, $source) {
            $list = $this->store->rows('price_lists')->find($listId) ?? abort(404);
            $code = trim((string) ($row['code'] ?? ''));
            $name = trim((string) ($row['name'] ?? ''));
            $price = PersianText::parseInteger($row['price'] ?? null);
            $stock = ($row['stock'] ?? '') === '' || ($row['stock'] ?? null) === null
                ? null : PersianText::parseInteger($row['stock']);
            $unit = trim((string) ($row['unit'] ?? '')) ?: null;
            $this->store->check($code !== '' && mb_strlen($code) <= 80, __('shop.estelam.error_code'));
            $this->store->check($name !== '' && mb_strlen($name) <= 200, __('shop.estelam.error_name'));
            $this->store->check($price !== null && $price >= 1 && $price <= 999999999999, __('shop.estelam.error_price'));
            $this->store->check($stock === null || ($stock >= 0 && $stock <= 1000000), __('shop.estelam.error_stock'));

            $codeNormalized = PersianText::normalizeCode($code);
            $existing = $this->store->rows('price_items')
                ->where('price_list_id', $list->id)->where('code_normalized', $codeNormalized)->first();
            $values = [
                'code' => $code, 'code_normalized' => $codeNormalized,
                'name' => $name, 'name_normalized' => PersianText::normalize($name),
                'price' => $price, 'stock' => $stock, 'unit' => $unit,
                'active' => 1, 'updated_at' => now(),
            ];
            if ($existing) {
                $this->store->rows('price_items')->where('id', $existing->id)->update($values);
                $itemId = $existing->id;
                if ((int) $existing->price !== $price) {
                    $this->recordHistory($itemId, (int) $existing->price, $price, $source);
                }
            } else {
                $itemId = $this->store->add('price_items', $values + [
                    'price_list_id' => $list->id, 'created_at' => now(),
                ]);
                $this->recordHistory($itemId, null, $price, $source);
            }
            $item = $this->store->rows('price_items')->find($itemId);
            $this->syncProduct($item);

            return $this->store->rows('price_items')->find($itemId);
        });
    }

    public function setItemActive(int $itemId, bool $active): void
    {
        DB::transaction(function () use ($itemId, $active) {
            $item = $this->store->rows('price_items')->find($itemId) ?? abort(404);
            $this->store->rows('price_items')->where('id', $item->id)
                ->update(['active' => $active ? 1 : 0, 'updated_at' => now()]);
            $this->syncProduct($this->store->rows('price_items')->find($item->id));
        });
    }

    private function recordHistory(int $itemId, ?int $oldPrice, int $newPrice, string $source): void
    {
        $this->store->add('price_history', [
            'price_item_id' => $itemId, 'old_price' => $oldPrice,
            'new_price' => $newPrice, 'source' => $source, 'created_at' => now(),
        ]);
    }

    /**
     * Keep a catalog product mirroring the price row so the existing order
     * core (reservation, stock check, deposit/balance) works unchanged.
     * Stock may not drop below what is already reserved.
     */
    private function syncProduct(object $item): void
    {
        $list = $this->store->rows('price_lists')->find($item->price_list_id);
        $active = $item->active && ($list?->active ?? false) ? 1 : 0;
        $sku = mb_substr('EY'.$item->price_list_id.'-'.$item->code_normalized, 0, 80);
        $values = [
            'name' => $item->name, 'sku' => $sku, 'price' => $item->price,
            'stock' => $item->stock, 'active' => $active, 'unit' => $item->unit,
        ];
        if ($item->product_id && $this->store->rows('products')->find($item->product_id)) {
            if ($item->stock !== null) {
                $reserved = $this->store->rows('reservations')
                    ->where('product_id', $item->product_id)->where('status', 'active')->sum('qty');
                $this->store->check($item->stock >= $reserved, __('shop.errors.stock_below_reserved'));
            }
            $this->store->rows('products')->where('id', $item->product_id)->update($values);

            return;
        }
        $productId = $this->store->add('products', $values);
        $this->store->rows('price_items')->where('id', $item->id)->update(['product_id' => $productId]);
    }

    /** Available = list stock minus active reservations (null = not tracked). */
    public function availableStock(object $item): ?int
    {
        if ($item->stock === null) {
            return null;
        }
        $reserved = $item->product_id
            ? $this->store->rows('reservations')->where('product_id', $item->product_id)
                ->where('status', 'active')->sum('qty')
            : 0;

        return max(0, (int) $item->stock - (int) $reserved);
    }

    /**
     * Persian-aware search over active lists. Exact code wins, then exact
     * name, then every query token inside the name, then substring.
     *
     * @return Collection<int, object>
     */
    public function search(string $query, int $limit = 5): Collection
    {
        $normalized = PersianText::normalize($query);
        $code = PersianText::normalizeCode($query);
        if ($normalized === '') {
            return collect();
        }
        $items = DB::table('price_items')
            ->where('price_items.shop_id', $this->store->shop)
            ->join('price_lists', 'price_lists.id', '=', 'price_items.price_list_id')
            ->where('price_items.active', 1)->where('price_lists.active', 1)
            ->select('price_items.*', 'price_lists.supplier_name', 'price_lists.title as list_title')
            ->get();

        $tokens = explode(' ', $normalized);
        $scored = $items->map(function ($item) use ($normalized, $code, $tokens) {
            $score = match (true) {
                $code !== '' && $item->code_normalized === $code => 0,
                $item->name_normalized === $normalized => 1,
                collect($tokens)->every(fn ($token) => str_contains($item->name_normalized, $token)) => 2,
                str_contains($item->name_normalized, $normalized) => 3,
                $code !== '' && str_contains($item->code_normalized, $code) => 4,
                default => null,
            };

            return $score === null ? null : [$score, $item];
        })->filter()->sortBy(fn ($pair) => [$pair[0], $pair[1]->id])->take($limit);

        return $scored->map(fn ($pair) => $pair[1])->values();
    }

    public function replyFor(object $item): string
    {
        $stock = $this->availableStock($item);

        return __('shop.estelam.reply', [
            'name' => $item->name,
            'code' => $item->code,
            'price' => PersianText::faDigits(number_format((int) $item->price)),
            'unit' => $item->unit ?: __('shop.common.unit'),
            'stock' => $stock === null
                ? __('shop.estelam.stock_unknown')
                : PersianText::faDigits(number_format($stock)),
            'updated' => PersianText::faDigits(substr((string) $item->updated_at, 0, 16)),
        ]);
    }

    public function ambiguousReply(Collection $items): string
    {
        $lines = $items->map(fn ($item) => __('shop.estelam.option_line', [
            'code' => $item->code, 'name' => $item->name,
        ]))->implode("\n");

        return __('shop.estelam.reply_ambiguous', ['options' => $lines]);
    }

    /**
     * Record and answer one inquiry. $externalKey dedupes webhook retries:
     * the same key returns the stored answer and records nothing new.
     *
     * @return array{status:string, reply:string, items:Collection, inquiry_id:int}
     */
    public function inquire(string $query, string $channel, ?int $conversationId = null, ?string $externalKey = null): array
    {
        if ($externalKey) {
            $prior = $this->store->rows('price_inquiries')->where('external_key', $externalKey)->first();
            if ($prior) {
                return [
                    'status' => $prior->status, 'reply' => (string) $prior->reply_text,
                    'items' => $this->search($query), 'inquiry_id' => $prior->id,
                ];
            }
        }
        $items = $this->search($query);
        [$status, $reply, $itemId] = match (true) {
            $items->count() === 1 => ['answered', $this->replyFor($items->first()), $items->first()->id],
            $items->count() > 1 => ['ambiguous', $this->ambiguousReply($items), null],
            default => ['unanswered', __('shop.estelam.reply_unanswered'), null],
        };
        $inquiryId = $this->store->add('price_inquiries', [
            'channel_kind' => $channel, 'conversation_id' => $conversationId,
            'query_text' => mb_substr($query, 0, 500),
            'normalized' => PersianText::normalize($query),
            'status' => $status, 'price_item_id' => $itemId,
            'result_count' => $items->count(), 'reply_text' => $reply,
            'external_key' => $externalKey,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['status' => $status, 'reply' => $reply, 'items' => $items, 'inquiry_id' => $inquiryId];
    }

    /**
     * Convert an inquiry / price row into a Sefaresh Yar order with stock
     * reservation; deposit and balance then follow the existing payment
     * flow. Idempotent on $externalKey and on an already-ordered inquiry.
     */
    public function convert(int $itemId, int $qty, string $channel, string $externalKey, ?int $conversationId = null, ?string $name = null, ?string $mobile = null, ?int $inquiryId = null): int
    {
        return DB::transaction(function () use ($itemId, $qty, $channel, $externalKey, $conversationId, $name, $mobile, $inquiryId) {
            $this->store->check($qty >= 1 && $qty <= 100000, __('shop.estelam.error_qty'));
            if ($inquiryId) {
                $inquiry = $this->store->rows('price_inquiries')->find($inquiryId) ?? abort(404);
                if ($inquiry->order_id) {
                    return (int) $inquiry->order_id;
                }
            }
            $priorOrder = $this->store->rows('orders')
                ->where('channel_kind', $channel)->where('external_id', $externalKey)->first();
            if ($priorOrder) {
                return (int) $priorOrder->id;
            }
            $item = $this->store->rows('price_items')->where('active', 1)->find($itemId) ?? abort(404);
            $list = $this->store->rows('price_lists')->where('active', 1)->find($item->price_list_id) ?? abort(404);
            $this->syncProduct($item);
            $item = $this->store->rows('price_items')->find($item->id);

            $orderId = $this->store->apply('order', [
                'external_id' => $externalKey,
                'channel_kind' => $channel,
                'conversation_id' => $conversationId,
                'title' => $item->name.' ('.$item->code.')',
                'amount' => (int) $item->price * $qty,
                'qty' => $qty,
                'items' => [['product_id' => $item->product_id, 'qty' => $qty]],
                'name' => $name,
                'mobile' => $mobile,
                'next_action' => __('shop.estelam.next_action_deposit'),
                'source_text' => __('shop.estelam.source_text', [
                    'supplier' => $list->supplier_name, 'code' => $item->code,
                ]),
            ]);
            // Snapshot which price row the order came from; later list
            // updates never touch this order's amount or line price.
            $this->store->rows('order_lines')->where('order_id', $orderId)
                ->update(['price_item_id' => $item->id, 'price_list_id' => $list->id]);
            if ($conversationId) {
                // The chat stays open for the deposit receipt conversation.
                $this->store->rows('conversations')->where('id', $conversationId)
                    ->update(['status' => 'open', 'next_action' => __('shop.estelam.next_action_deposit')]);
            }
            if ($inquiryId) {
                $this->store->rows('price_inquiries')->where('id', $inquiryId)
                    ->update(['status' => 'ordered', 'order_id' => $orderId, 'price_item_id' => $item->id, 'updated_at' => now()]);
            }

            return $orderId;
        });
    }

    /** Parse an uploaded Excel/CSV price list into raw rows (header aliases fa/en). */
    public function parseSpreadsheet(UploadedFile $upload): array
    {
        $file = Spreadsheet::open($upload);
        $header = fgetcsv($file, 0, ',', '"', '');
        $this->store->check(is_array($header), __('shop.errors.empty_file'));
        $aliases = [
            'code' => ['code', 'sku', 'کد', 'کد کالا', 'کدکالا'],
            'name' => ['name', 'نام', 'نام کالا', 'شرح', 'شرح کالا', 'عنوان'],
            'price' => ['price', 'قیمت', 'قیمت فروش', 'فی'],
            'stock' => ['stock', 'موجودی', 'تعداد'],
            'unit' => ['unit', 'واحد'],
        ];
        $columns = [];
        foreach ($header as $index => $cell) {
            $key = PersianText::normalize(str_replace("\xEF\xBB\xBF", '', (string) $cell));
            foreach ($aliases as $field => $names) {
                if (in_array($key, array_map(fn ($name) => PersianText::normalize($name), $names), true)
                    && ! isset($columns[$field])) {
                    $columns[$field] = $index;
                }
            }
        }
        $this->store->check(
            isset($columns['code'], $columns['name'], $columns['price']),
            __('shop.estelam.error_columns')
        );
        $rows = [];
        $line = 1;
        while (($values = fgetcsv($file, 0, ',', '"', '')) !== false) {
            $line++;
            if ($values === [null] || collect($values)->every(fn ($value) => trim((string) $value) === '')) {
                continue;
            }
            $this->store->check(count($rows) < 1000, __('shop.errors.invalid_row'));
            $row = ['_line' => $line];
            foreach ($columns as $field => $index) {
                $row[$field] = trim((string) ($values[$index] ?? ''));
            }
            $rows[] = $row;
        }
        fclose($file);

        return $rows;
    }

    /**
     * Validate import rows without writing: per-row errors plus the action
     * each valid row would take (create / update with old→new price / same).
     */
    public function previewImport(int $listId, array $rows): array
    {
        $list = $this->store->rows('price_lists')->find($listId) ?? abort(404);
        $valid = [];
        $errors = [];
        $seen = [];
        foreach ($rows as $row) {
            $line = (int) ($row['_line'] ?? 0);
            $code = trim((string) ($row['code'] ?? ''));
            $name = trim((string) ($row['name'] ?? ''));
            $price = PersianText::parseInteger($row['price'] ?? null);
            $stock = ($row['stock'] ?? '') === '' ? null : PersianText::parseInteger($row['stock'] ?? null);
            $problem = match (true) {
                $code === '' || mb_strlen($code) > 80 => __('shop.estelam.error_code'),
                $name === '' || mb_strlen($name) > 200 => __('shop.estelam.error_name'),
                $price === null || $price < 1 || $price > 999999999999 => __('shop.estelam.error_price'),
                ($row['stock'] ?? '') !== '' && ($stock === null || $stock < 0 || $stock > 1000000) => __('shop.estelam.error_stock'),
                isset($seen[PersianText::normalizeCode($code)]) => __('shop.estelam.error_duplicate', ['code' => $code]),
                default => null,
            };
            $existing = null;
            if ($problem === null) {
                $seen[PersianText::normalizeCode($code)] = true;
                $existing = $this->store->rows('price_items')
                    ->where('price_list_id', $list->id)
                    ->where('code_normalized', PersianText::normalizeCode($code))->first();
                if ($existing && $stock !== null && $existing->product_id) {
                    $reserved = $this->store->rows('reservations')
                        ->where('product_id', $existing->product_id)->where('status', 'active')->sum('qty');
                    if ($stock < $reserved) {
                        $problem = __('shop.errors.stock_below_reserved');
                    }
                }
            }
            if ($problem !== null) {
                $errors[] = ['line' => $line, 'code' => $code, 'message' => $problem];

                continue;
            }
            $valid[] = $row + [
                'action' => $existing === null ? 'create'
                    : ((int) $existing->price === $price && $existing->name === $name ? 'unchanged' : 'update'),
                'old_price' => $existing?->price,
                'new_price' => $price,
            ];
        }

        return ['valid' => $valid, 'errors' => $errors];
    }

    /** Apply a previewed import: valid rows in, error rows reported, never half a row. */
    public function applyImport(int $listId, array $rows, string $source = 'import'): array
    {
        $preview = $this->previewImport($listId, $rows);
        $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
        DB::transaction(function () use ($listId, $preview, $source, &$counts) {
            foreach ($preview['valid'] as $row) {
                $this->upsertItem($listId, $row, $source);
                $counts[match ($row['action']) {
                    'create' => 'created', 'update' => 'updated', default => 'unchanged',
                }]++;
            }
            $this->store->rows('price_lists')->where('id', $listId)->update(['updated_at' => now()]);
        });

        return $counts + ['errors' => $preview['errors']];
    }
}
