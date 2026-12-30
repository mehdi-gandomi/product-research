<?php

use App\ChatOrder;
use App\Models\User;
use App\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2027-01-04 08:00:00'));
});

afterEach(function () {
    Carbon::setTestNow();
});

/** One stocked product with a sku and a variant, in shop 1. */
function chatCatalog(): array
{
    $store = new Store(1);
    $product = $store->apply('product', ['name' => 'مانتو', 'sku' => 'MNT-1', 'price' => 900000, 'stock' => 5]);
    $variant = $store->apply('variant', ['product_id' => $product, 'label' => 'مشکی · L', 'price' => 950000, 'stock' => 3]);

    return [$store, $product, $variant];
}

function chatPost($test, array $payload, string $secret, string $key = 'chat-order-0001', ?int $timestamp = null, int $shop = 1)
{
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
    $timestamp = (string) ($timestamp ?? now()->timestamp);

    return $test->call('POST', "/api/chat/orders/$shop", [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_CHAT_ORDER_TIMESTAMP' => $timestamp,
        'HTTP_X_CHAT_ORDER_SIGNATURE' => ChatOrder::signature($secret, $timestamp, $body),
        'HTTP_IDEMPOTENCY_KEY' => $key,
    ], $body);
}

it('creates a queued order from chat with reservation and next action', function () {
    [$store, $product, $variant] = chatCatalog();
    (new ChatOrder($store))->saveSecret('chat-secret-123456');

    $response = chatPost($this, [
        'items' => [['sku' => 'MNT-1', 'variant_id' => $variant, 'qty' => 2]],
        'customer_name' => 'سارا محمدی',
        'customer_mobile' => '09123456789',
        'source_text' => 'همین مانتو مشکی سایز L رو می‌خوام، دو تا',
    ], 'chat-secret-123456');

    $response->assertOk()
        ->assertJsonPath('order_code', 'SY-1-1')
        ->assertJsonPath('stage', 'new')
        ->assertJsonPath('amount', 1900000)
        ->assertJsonPath('balance', 1900000)
        ->assertJsonPath('duplicate', false);
    expect($response->json('next_action'))->not->toBeEmpty()
        ->and($response->json('reservation_expires_at'))->not->toBeNull();

    $order = $store->rows('orders')->find(1);
    expect($order->channel_kind)->toBe('dadban')
        ->and($order->next_action)->not->toBeEmpty()
        ->and($store->rows('reservations')->where('order_id', 1)->where('status', 'active')->sum('qty'))->toBe(2)
        ->and($store->rows('customers')->where('mobile', '09123456789')->exists())->toBeTrue();
});

it('returns the same order for a repeated idempotency key and creates nothing new', function () {
    [$store, $product] = chatCatalog();
    (new ChatOrder($store))->saveSecret('chat-secret-123456');
    $payload = ['items' => [['product_id' => $product, 'qty' => 1]], 'customer_mobile' => '09123456789'];

    chatPost($this, $payload, 'chat-secret-123456')->assertOk()->assertJsonPath('duplicate', false);
    chatPost($this, $payload, 'chat-secret-123456')->assertOk()
        ->assertJsonPath('order_code', 'SY-1-1')
        ->assertJsonPath('duplicate', true);

    expect($store->rows('orders')->count())->toBe(1)
        ->and($store->rows('reservations')->count())->toBe(1);
});

it('rejects the same idempotency key with a different payload', function () {
    [$store, $product] = chatCatalog();
    (new ChatOrder($store))->saveSecret('chat-secret-123456');

    chatPost($this, ['items' => [['product_id' => $product, 'qty' => 1]]], 'chat-secret-123456')->assertOk();
    chatPost($this, ['items' => [['product_id' => $product, 'qty' => 2]]], 'chat-secret-123456')->assertStatus(422);

    expect($store->rows('orders')->count())->toBe(1);
});

it('rejects a bad signature, a stale timestamp and a missing key', function () {
    [$store, $product] = chatCatalog();
    (new ChatOrder($store))->saveSecret('chat-secret-123456');
    $payload = ['items' => [['product_id' => $product, 'qty' => 1]]];

    chatPost($this, $payload, 'wrong-secret-123456')->assertStatus(401);
    chatPost($this, $payload, 'chat-secret-123456', timestamp: now()->timestamp - 3600)->assertStatus(401);
    chatPost($this, $payload, 'chat-secret-123456', key: '')->assertStatus(422);

    expect($store->rows('orders')->count())->toBe(0);
});

it('stays off until a key is configured and never trusts a caller amount', function () {
    [$store, $product] = chatCatalog();
    $payload = ['items' => [['product_id' => $product, 'qty' => 1]]];

    chatPost($this, $payload, 'chat-secret-123456')->assertStatus(503);

    (new ChatOrder($store))->saveSecret('chat-secret-123456');
    chatPost($this, $payload + ['amount' => 1], 'chat-secret-123456')->assertStatus(422);
    chatPost($this, ['items' => [['sku' => 'NOPE', 'qty' => 1]]], 'chat-secret-123456', key: 'chat-order-0002')->assertStatus(422);

    expect($store->rows('orders')->count())->toBe(0);
});

it('accepts the env fallback secret only for the named shop', function () {
    [$store, $product] = chatCatalog();
    DB::table('shops')->insert(['id' => 2, 'name' => 'فروشگاه دوم']);
    config(['services.chat_order.shop' => 1, 'services.chat_order.secret' => 'env-secret-123456']);
    $payload = ['items' => [['product_id' => $product, 'qty' => 1]]];

    chatPost($this, $payload, 'env-secret-123456')->assertOk();
    chatPost($this, $payload, 'env-secret-123456', key: 'chat-order-0003', shop: 2)->assertStatus(503);
});

it('stores the panel secret encrypted and only for admins', function () {
    [$store] = chatCatalog();
    $admin = User::factory()->create(['shop_id' => 1, 'role' => 'admin']);
    $sales = User::factory()->create(['shop_id' => 1, 'role' => 'sales']);

    $this->actingAs($sales)->post('/workspace/chat-order/settings', ['chat_secret' => 'panel-secret-123456'])->assertForbidden();
    $this->actingAs($admin)->post('/workspace/chat-order/settings', ['chat_secret' => 'panel-secret-123456'])->assertRedirect();

    $raw = $store->rows('settings')->where('key', ChatOrder::SETTING_KEY)->value('value');
    expect($raw)->not->toContain('panel-secret-123456')
        ->and(json_decode(Crypt::decryptString($raw), true)['secret'])->toBe('panel-secret-123456')
        ->and((new ChatOrder($store))->configured())->toBeTrue();

    $this->actingAs($admin)->get('/workspace?tab=inbox')->assertOk()
        ->assertSee(__('shop.chat_order.title'))
        ->assertDontSee('panel-secret-123456');
});

it('keeps the previous manual order path working beside the chat API', function () {
    [$store, $product] = chatCatalog();
    (new ChatOrder($store))->saveSecret('chat-secret-123456');

    $manual = $store->apply('order', [
        'title' => 'سفارش دستی', 'amount' => 900000, 'channel_kind' => 'instagram',
        'external_id' => 'manual-1', 'product_id' => $product, 'qty' => 1,
    ]);
    chatPost($this, ['items' => [['product_id' => $product, 'qty' => 1]]], 'chat-secret-123456')->assertOk();

    expect($store->rows('orders')->count())->toBe(2)
        ->and($store->rows('orders')->find($manual)->channel_kind)->toBe('instagram')
        ->and($store->rows('reservations')->where('status', 'active')->sum('qty'))->toBe(2);
    $this->get('/')->assertOk();
});
