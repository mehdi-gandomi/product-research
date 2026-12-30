<?php

use App\DirectYar;
use App\Models\User;
use App\Store;
use Database\Seeders\DirectYarSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

function directModule(int $shop = 1, bool $enable = true): DirectYar
{
    $module = new DirectYar(new Store($shop));
    if ($enable) {
        $module->setEnabled(true);
    }

    return $module;
}

/** Clothing catalog: one product, three size/color variants, one sold out. */
function clothingCatalog(Store $store): array
{
    $product = $store->apply('product', ['name' => 'مانتو تابستانی', 'sku' => 'MNT-01', 'price' => 1450000, 'stock' => 10]);
    $cream38 = $store->apply('variant', ['product_id' => $product, 'label' => 'سایز ۳۸ · کرم', 'price' => 1450000, 'stock' => 4]);
    $black42 = $store->apply('variant', ['product_id' => $product, 'label' => 'سایز ۴۲ · مشکی', 'price' => 1520000, 'stock' => 2]);
    $black44 = $store->apply('variant', ['product_id' => $product, 'label' => 'سایز ۴۴ · مشکی', 'price' => 1520000, 'stock' => 0]);

    return [$product, $cream38, $black42, $black44];
}

function directChat(Store $store, string $sender = 'client-1'): int
{
    return $store->add('conversations', [
        'channel_kind' => 'instagram', 'external_id' => $sender,
        'customer_name' => $sender, 'last_message' => 'قیمت', 'unread' => 1,
        'status' => 'open', 'next_action' => 'پاسخ', 'last_customer_at' => now(),
        'updated_at' => now(),
    ]);
}

function igConfig(): void
{
    config([
        'services.social.instagram' => 'secret',
        'services.social.tokens.instagram' => 'test',
        'services.social.endpoints.instagram' => 'https://graph.instagram.com/example/messages',
    ]);
    Queue::fake();
    Http::fake(['graph.instagram.com/*' => Http::response(['message_id' => 'abc'])]);
}

function igPost($test, array $payload, bool $signed = true)
{
    $headers = $signed
        ? ['X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', json_encode($payload), 'secret')]
        : [];

    return $test->postJson('/hooks/instagram', $payload, $headers);
}

function commentPayload(string $id, string $text, string $sender = 'client-1', string $media = '555', array $extra = []): array
{
    return ['entry' => [['id' => 'shop-account', 'changes' => [[
        'field' => 'comments',
        'value' => ['from' => ['id' => $sender], 'id' => $id, 'media' => ['id' => $media], 'text' => $text] + $extra,
    ]]]]];
}

function dmPayload(string $mid, string $text, string $sender = 'client-1', array $extra = []): array
{
    return ['entry' => [['id' => 'shop-account', 'messaging' => [[
        'sender' => ['id' => $sender],
        'timestamp' => now()->getTimestampMs(),
        'message' => ['mid' => $mid, 'text' => $text],
    ] + $extra]]]];
}

it('keeps the previous Instagram behaviour while Direct Yar is off', function () {
    igConfig();
    $module = directModule(enable: false);
    [$product] = clothingCatalog($module->store);
    $module->createRule('قیمت مانتو', ['قیمت'], $product);
    // Old keyword private-reply rule, as before phase 3.
    $module->store->add('ig_rules', [
        'kind' => 'keyword', 'name' => 'قدیمی', 'keyword' => 'قیمت',
        'match_type' => 'contains', 'reply_text' => 'پاسخ قبلی', 'active' => 1,
    ]);
    expect($module->enabled())->toBeFalse();

    igPost($this, commentPayload('c1', 'قیمت'))->assertOk();
    $this->assertDatabaseCount('direct_sessions', 0)->assertDatabaseCount('direct_events', 0);
    $outbox = DB::table('outbox')->sole();
    expect(json_decode($outbox->payload)->body)->toBe('پاسخ قبلی');
});

it('answers a keyword comment with a private DM of catalog price and variants, once', function () {
    igConfig();
    $module = directModule();
    [$product, $cream38] = clothingCatalog($module->store);
    $module->createRule('قیمت مانتو', ['قیمت', 'موجوده'], $product, '555');

    igPost($this, commentPayload('c1', 'قیمتش چنده؟ قیمت'))->assertOk();
    igPost($this, commentPayload('c1', 'قیمت'))->assertOk(); // Meta retry
    $this->assertDatabaseCount('outbox', 1)->assertDatabaseCount('direct_sessions', 1);
    $payload = json_decode(DB::table('outbox')->sole()->payload);
    expect($payload->commentId)->toBe('c1')
        ->and($payload->body)->toContain('مانتو تابستانی')
        ->and($payload->body)->toContain('۱٬۴۵۰٬۰۰۰')
        ->and($payload->body)->toContain('سایز ۴۴ · مشکی')
        ->and($payload->body)->toContain(__('shop.direct.stock_out'))
        ->and(collect($payload->quickReplies)->pluck('payload')->all())
        ->toContain('directyar:variant:'.$cream38);
    // A comment on another post does not match the media-bound rule.
    igPost($this, commentPayload('c2', 'قیمت', media: '999'))->assertOk();
    $this->assertDatabaseCount('outbox', 1);
    $stats = $module->campaignStats();
    expect($stats['comments'])->toBe(1)->and($stats['dms'])->toBe(1)->and($stats['orders'])->toBe(0);
});

it('rejects an unsigned Meta webhook', function () {
    igConfig();
    directModule();
    igPost($this, commentPayload('c1', 'قیمت'), signed: false)->assertForbidden();
    $this->assertDatabaseCount('conversations', 0);
});

it('runs the DM flow to a reserved order with deposit and balance, without duplicates', function () {
    igConfig();
    $module = directModule();
    $module->saveSettings(false, 20, 30);
    [$product, $cream38, $black42] = clothingCatalog($module->store);
    $module->createRule('قیمت مانتو', ['قیمت'], $product);

    igPost($this, commentPayload('c1', 'قیمت'))->assertOk();
    // Choose by quick-reply payload, then confirm by text.
    $choose = dmPayload('m1', 'سایز ۴۲ · مشکی');
    $choose['entry'][0]['messaging'][0]['message']['quick_reply'] = ['payload' => 'directyar:variant:'.$black42];
    igPost($this, $choose)->assertOk();
    $confirmReply = json_decode(DB::table('outbox')->latest('id')->first()->payload)->body;
    expect($confirmReply)->toContain('۱٬۵۲۰٬۰۰۰')   // variant catalog price
        ->and($confirmReply)->toContain('۴۵۶٬۰۰۰')  // 30% deposit
        ->and($confirmReply)->toContain('۱٬۰۶۴٬۰۰۰'); // balance
    igPost($this, dmPayload('m2', 'تأیید'))->assertOk();
    igPost($this, dmPayload('m2', 'تأیید'))->assertOk(); // duplicate delivery
    igPost($this, dmPayload('m3', 'تأیید'))->assertOk(); // second confirm, no session

    $this->assertDatabaseCount('orders', 1);
    $order = DB::table('orders')->sole();
    expect((int) $order->amount)->toBe(1520000)
        ->and($order->channel_kind)->toBe('instagram')
        ->and($order->next_action)->toBe(__('shop.direct.next_action_deposit'));
    $this->assertDatabaseHas('order_lines', [
        'order_id' => $order->id, 'product_id' => $product,
        'variant_id' => $black42, 'unit_price' => 1520000, 'qty' => 1,
    ]);
    $this->assertDatabaseHas('reservations', [
        'order_id' => $order->id, 'variant_id' => $black42, 'status' => 'active',
    ]);
    // Conversation reopened for the deposit receipt.
    $this->assertDatabaseHas('conversations', ['id' => $order->conversation_id, 'status' => 'open']);
    $stats = $module->campaignStats();
    expect($stats['comments'])->toBe(1)->and($stats['orders'])->toBe(1)
        ->and($stats['conversion'])->toBe(100.0)
        ->and($stats['by_media'][0]['media_id'])->toBe('555')
        ->and($stats['by_rule'][0]['orders'])->toBe(1);
    // A later catalog price change never rewrites the registered order.
    DB::table('product_variants')->where('id', $black42)->update(['price' => 2000000]);
    expect((int) DB::table('orders')->sole()->amount)->toBe(1520000);
});

it('refuses a sold-out variant and offers the available ones instead', function () {
    $module = directModule();
    [$product] = clothingCatalog($module->store);
    $module->createRule('قیمت مانتو', ['قیمت'], $product);
    $chat = directChat($module->store);

    $module->handleComment($chat, 'قیمت', 'c1', '555', following: true);
    $result = $module->handleDm($chat, 'سایز ۴۴ · مشکی');
    expect($result['reply'])->toContain(__('shop.direct.reply_variant_out', ['label' => 'سایز ۴۴ · مشکی']))
        ->and($result['reply'])->toContain('سایز ۳۸ · کرم');
    $this->assertDatabaseCount('orders', 0);
    // Choosing by number still works after the refusal.
    $result = $module->handleDm($chat, '۱');
    expect($result['reply'])->toContain('سایز ۳۸ · کرم');
    $result = $module->handleDm($chat, 'تأیید');
    expect($result['status'])->toBe('ordered')->and($result['order_id'])->not->toBeNull();
});

it('applies the optional follow gate per rule and proceeds after «فالو کردم»', function () {
    $module = directModule();
    [$product] = clothingCatalog($module->store);
    $module->createRule('قیمت مانتو', ['قیمت'], $product, followGate: true);
    $chat = directChat($module->store);
    expect($module->followGate())->toBeFalse(); // shop-wide gate off by default

    $result = $module->handleComment($chat, 'قیمت', 'c1', '555', following: false);
    expect($result['reply'])->toBe(__('shop.direct.reply_follow_gate'))
        ->and($result['options'][0]['payload'])->toBe('directyar:followed');
    $result = $module->handleDm($chat, 'سلام');
    expect($result['reply'])->toBe(__('shop.direct.reply_follow_gate'));
    $result = $module->handleDm($chat, 'فالو کردم');
    expect($result['reply'])->toContain('مانتو تابستانی')
        ->and($result['options'])->not->toBeEmpty();
    // A follower passes straight through.
    $chat2 = directChat($module->store, 'client-2');
    $result = $module->handleComment($chat2, 'قیمت', 'c2', '555', following: true);
    expect($result['reply'])->toContain('مانتو تابستانی');
});

it('hands the conversation to a human and stops the bot', function () {
    $module = directModule();
    [$product] = clothingCatalog($module->store);
    $module->createRule('قیمت مانتو', ['قیمت'], $product);
    $chat = directChat($module->store);

    $module->handleComment($chat, 'قیمت', 'c1', '555', following: true);
    $result = $module->handleDm($chat, 'اپراتور میخوام');
    expect($result['status'])->toBe('human')
        ->and($result['reply'])->toBe(__('shop.direct.reply_human'));
    $this->assertDatabaseHas('conversations', [
        'id' => $chat, 'automation_paused' => 1,
        'next_action' => __('shop.direct.next_action_human'),
    ]);
    $result = $module->handleDm($chat, 'قیمت');
    expect($result['status'])->toBe('paused')->and($result['reply'])->toBeNull();
    $result = $module->handleComment($chat, 'قیمت', 'c2', '555', following: true);
    expect($result['status'])->toBe('paused')->and($result['reply'])->toBeNull();
});

it('sends nothing outside Meta 24-hour window and refers to a human', function () {
    igConfig();
    $module = directModule();
    [$product] = clothingCatalog($module->store);
    $module->createRule('قیمت مانتو', ['قیمت'], $product);
    igPost($this, commentPayload('c1', 'قیمت'))->assertOk();
    $this->assertDatabaseCount('outbox', 1);

    // A DM whose Meta timestamp is 25 hours old: replying is forbidden.
    $stale = dmPayload('m-old', 'سایز ۳۸ · کرم');
    $stale['entry'][0]['messaging'][0]['timestamp'] = now()->subHours(25)->getTimestampMs();
    igPost($this, $stale)->assertOk();
    $this->assertDatabaseCount('outbox', 1)->assertDatabaseCount('orders', 0);
    $chat = DB::table('conversations')->sole();
    expect((int) $chat->automation_paused)->toBe(1)
        ->and($chat->next_action)->toBe(__('shop.direct.next_action_human'));
    $this->assertDatabaseHas('direct_events', ['type' => 'blocked_window', 'simulated' => 0]);

    // Bot-initiated follow-up outside the window is blocked the same way.
    $module2 = directModule();
    $chat2 = directChat($module2->store, 'client-9');
    DB::table('conversations')->where('id', $chat2)->update(['last_customer_at' => now()->subHours(25)]);
    $result = $module2->attemptFollowUp($chat2, 'پیگیری');
    expect($result['status'])->toBe('blocked_window')->and($result['reply'])->toBeNull();
});

it('enforces the per-shop send rate cap', function () {
    $module = directModule();
    $module->saveSettings(false, 1, 30);
    [$product] = clothingCatalog($module->store);
    $module->createRule('قیمت مانتو', ['قیمت'], $product);

    $first = $module->handleComment(directChat($module->store, 'a'), 'قیمت', 'c1', '555', following: true);
    expect($first['reply'])->not->toBeNull();
    $secondChat = directChat($module->store, 'b');
    $second = $module->handleComment($secondChat, 'قیمت', 'c2', '555', following: true);
    expect($second['status'])->toBe('rate_limited')->and($second['reply'])->toBeNull();
    $this->assertDatabaseHas('conversations', ['id' => $secondChat, 'automation_paused' => 1]);
    $this->assertDatabaseHas('direct_events', ['type' => 'rate_limited', 'simulated' => 0]);
});

it('simulates every ready scenario and free text without touching campaign stats', function () {
    $module = directModule();
    [$product] = clothingCatalog($module->store);
    $module->createRule('قیمت مانتو', ['قیمت'], $product);

    $comment = $module->simulate('comment_price');
    expect($comment['transcript'][0]['from'])->toBe('customer')
        ->and($comment['transcript'][1]['text'])->toContain('مانتو تابستانی');

    $order = $module->simulate('choose_variant');
    expect($order['status'])->toBe('ordered')->and($order['order_id'])->not->toBeNull();
    $this->assertDatabaseHas('orders', ['id' => $order['order_id']]);
    expect(DB::table('orders')->find($order['order_id'])->source_text)
        ->toContain(__('shop.direct.simulated'));

    $unavailable = $module->simulate('unavailable');
    expect(collect($unavailable['transcript'])->pluck('text')->implode("\n"))
        ->toContain(__('shop.direct.stock_out'));

    $gate = $module->simulate('follow_gate');
    $gateText = collect($gate['transcript'])->pluck('text')->implode("\n");
    expect($gateText)->toContain(__('shop.direct.reply_follow_gate'))
        ->and($gateText)->toContain('مانتو تابستانی');

    $human = $module->simulate('human');
    $humanText = collect($human['transcript'])->pluck('text')->implode("\n");
    expect($human['status'])->toBe('human')
        ->and($humanText)->toContain(__('shop.direct.simulator_status_paused'));

    $window = $module->simulate('window_expired');
    expect($window['status'])->toBe('blocked_window');

    $free = $module->simulate('free_text', 'قیمت');
    expect($free['transcript'][0]['text'])->toBe('قیمت')
        ->and($free['transcript'][1]['text'])->toContain('مانتو تابستانی');

    $stats = $module->campaignStats();
    expect($stats['comments'])->toBe(0)->and($stats['orders'])->toBe(0)->and($stats['dms'])->toBe(0);
});

it('renders the panel tab and manages toggle, settings, rules and simulator', function () {
    $module = directModule(enable: false);
    [$product] = clothingCatalog($module->store);
    $this->actingAs(User::factory()->create(['shop_id' => 1, 'role' => 'admin']));

    $this->get('/workspace?tab=direct')->assertOk()
        ->assertSee(__('shop.direct.title'))
        ->assertSee(__('shop.direct.module_off'));
    $this->post('/workspace/direct/toggle', ['enabled' => 1])->assertSessionHasNoErrors();
    expect(directModule(enable: false)->enabled())->toBeTrue();
    $this->post('/workspace/direct/settings', [
        'follow_gate' => 0, 'rate_per_min' => 15, 'deposit_percent' => 40,
    ])->assertSessionHasNoErrors();
    $this->post('/workspace/direct/rules', [
        'name' => 'قیمت مانتو', 'keywords' => 'قیمت, موجوده',
        'product_id' => $product, 'match_type' => 'contains', 'follow_gate' => 0,
    ])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('ig_rules', ['kind' => 'directyar', 'product_id' => $product]);

    $this->get('/workspace?tab=direct')->assertOk()
        ->assertSee(__('shop.direct.stats_title'))
        ->assertSee(__('shop.direct.simulator_title'))
        ->assertSee(__('shop.direct.scenario_comment_price'));
    $this->post('/workspace/direct/simulate', ['scenario' => 'comment_price'])
        ->assertRedirect('/workspace?tab=direct')
        ->assertSessionHas('direct_simulator');
    $this->post('/workspace/direct/simulate', ['scenario' => 'free_text', 'text' => 'قیمت'])
        ->assertSessionHas('direct_simulator');

    // Finance cannot run the simulator or change the module.
    $this->actingAs(User::factory()->create(['shop_id' => 1, 'role' => 'finance']));
    $this->post('/workspace/direct/simulate', ['scenario' => 'comment_price'])->assertForbidden();
    $this->post('/workspace/direct/toggle', ['enabled' => 0])->assertForbidden();
});

it('seeds the sample clothing shop idempotently from the ready file', function () {
    (new DirectYarSeeder)->run();
    (new DirectYarSeeder)->run();

    $shop = DB::table('shops')->where('name', 'پوشاک نمونه دایرکت‌یار')->sole();
    expect(DB::table('products')->where('shop_id', $shop->id)->count())->toBe(2)
        ->and(DB::table('product_variants')->where('shop_id', $shop->id)->count())->toBe(7)
        ->and(DB::table('product_variants')->where('shop_id', $shop->id)->where('stock', 0)->count())->toBe(2)
        ->and(DB::table('ig_rules')->where('shop_id', $shop->id)->where('kind', 'directyar')->count())->toBe(1);
    $module = new DirectYar(new Store($shop->id));
    expect($module->enabled())->toBeTrue();
    $result = $module->simulate('choose_variant');
    expect($result['status'])->toBe('ordered');
});
