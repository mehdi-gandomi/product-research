<?php

use App\Filament\Auth\RegisterShop;
use App\Filament\Widgets\Orders;
use App\Jobs\ReceivePhoto;
use App\Jobs\SendReply;
use App\Models\Order;
use App\Models\User;
use App\Store;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);
it('protects shop data', function () {
    $this->getJson('/api/dashboard')->assertUnauthorized();
    $this->get('/workspace')->assertRedirect('/login');
});
it('renders local orders and protects inventory and finance', function () {
    Http::preventStrayRequests();
    $user = User::factory()->create(['shop_id' => 1, 'role' => 'admin']);
    $this->actingAs($user);
    $s = new Store(1);
    $product = $s->apply('product', ['name' => 'Sample', 'stock' => 1, 'price' => 100]);
    $data = ['title' => 'Sample order', 'amount' => 100, 'channel_kind' => 'telegram', 'qty' => 1, 'product_id' => $product, 'external_id' => fake()->uuid()];
    $this->post('/workspace/order', $data)->assertSessionHasNoErrors();
    $this->post('/workspace/order', $data)->assertSessionHasNoErrors();
    $this->post('/workspace/order', ['external_id' => fake()->uuid()] + $data)->assertSessionHasErrors('store');
    $this->assertDatabaseCount('orders', 1);
    $this->getJson('/api/dashboard')->assertJsonPath('orders.0.id', 1);
    Livewire::test(Orders::class)->assertSee('Sample order');
    $this->get('/admin')->assertOk();
    $s->apply('payment', ['id' => 1, 'amount' => 50, 'idempotency_key' => fake()->uuid()]);
    foreach (['orders', 'new', 'inbox', 'team', 'finance', 'reports', 'inventory'] as $tab) {
        $this->get('/workspace?tab='.$tab)->assertOk()->assertSee('csrf-token');
    }
    $this->post('/workspace/review', ['id' => 1, 'decision' => 'approved'])->assertSessionHasNoErrors();
    $this->getJson('/api/dashboard')->assertJsonPath('orders.0.balance', 50);
    $this->actingAs(User::factory()->create(['shop_id' => 2, 'role' => 'sales']));
    $this->getJson('/api/dashboard')->assertJsonCount(0, 'orders');
    $this->post('/workspace/review', ['id' => 1, 'decision' => 'approved'])->assertForbidden();
    $this->post('/workspace/stage', ['id' => 1, 'stage' => 'cancelled'])->assertNotFound();
});

it('authenticates incoming messages and uses catalog prices once', function () {
    config(['services.social.telegram' => 'secret']);
    $s = new Store(1);
    $s->apply('product', ['name' => 'Bag', 'sku' => 'B1', 'price' => 800, 'stock' => 1]);
    $body = ['update_id' => 100, 'message' => ['chat' => ['id' => 123], 'text' => '/order B1']];
    $this->postJson('/hooks/telegram', $body)->assertForbidden();
    for ($i = 0; $i < 2; $i++) {
        $this->postJson('/hooks/telegram', $body, ['X-Telegram-Bot-Api-Secret-Token' => 'secret'])->assertOk();
    }
    $this->assertDatabaseCount('orders', 1)->assertDatabaseHas('orders', ['amount' => 800]);
    $this->assertDatabaseCount('inbox_events', 1);
});
it('handles expiry, cancellation, versions and partial refunds', function () {
    $s = new Store(1);
    $p = $s->apply('product', ['name' => 'Bag', 'price' => 800, 'stock' => 1]);
    $data = ['title' => 'Bag', 'amount' => 800, 'channel_kind' => 'other', 'qty' => 1, 'product_id' => $p];
    $id = $s->apply('order', $data + ['external_id' => 'a']);
    $s->apply('revise', compact('id') + ['title' => 'Changed', 'amount' => 900]);
    $s->apply('confirm', compact('id') + ['version' => 2]);
    $s->apply('payment', compact('id') + ['amount' => 600, 'idempotency_key' => fake()->uuid()]);
    $s->apply('review', ['id' => 1, 'decision' => 'approved']);
    $s->apply('refund', compact('id') + ['amount' => 200, 'idempotency_key' => fake()->uuid()]);
    expect(Order::ledger(1)->find($id)->balance)->toBe(500);
    $s->apply('stage', compact('id') + ['stage' => 'cancelled']);
    $s->apply('order', $data + ['external_id' => 'b']);
    $s->rows('reservations')->where('status', 'active')->update(['expires_at' => now()->subHour()]);
    $s->apply('order', $data + ['external_id' => 'c']);
    $this->assertDatabaseHas('reservations', ['status' => 'expired']);
});

it('creates from Filament and restricts receipt downloads', function () {
    Storage::fake('local');
    $this->actingAs(User::factory()->create(['shop_id' => 1, 'role' => 'admin']));
    Livewire::test(Orders::class)->callAction(TestAction::make('createOrder')->table(), data: ['title' => 'Phone', 'channel_kind' => 'telegram', 'amount' => 100, 'qty' => 1])->assertHasNoActionErrors();
    $this->assertDatabaseHas('orders', ['title' => 'Phone']);
    $this->post('/workspace/payment', ['id' => 1, 'amount' => 40, 'proof' => UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf'), 'idempotency_key' => fake()->uuid()])->assertSessionHasNoErrors();
    $this->get('/receipts/1')->assertOk();
    $this->actingAs(User::factory()->create(['shop_id' => 2, 'role' => 'admin']));
    $this->get('/receipts/1')->assertNotFound();
});
it('checks Meta signatures before processing direct messages', function () {
    config(['services.social.instagram' => 'secret']);
    $payload = ['entry' => [['messaging' => [['sender' => ['id' => '1'], 'message' => ['mid' => 'one', 'text' => 'Hi']]]]]];
    $this->postJson('/hooks/instagram', $payload)->assertForbidden();
    $this->postJson('/hooks/instagram', $payload, ['X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', json_encode($payload), 'secret')])->assertOk();
    $this->assertDatabaseHas('conversations', ['channel_kind' => 'instagram', 'last_message' => 'Hi']);
});

it('queues one catalog reply and respects handoff', function () {
    Http::preventStrayRequests();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
    Queue::fake();
    config(['services.social.telegram' => 'secret', 'services.social.tokens.telegram' => 'test']);
    $s = new Store(1);
    $s->apply('product', ['name' => 'Bag', 'sku' => 'B1', 'price' => 800, 'stock' => 1]);
    $body = ['update_id' => 100, 'message' => ['chat' => ['id' => 123], 'text' => '/price B1']];
    $this->postJson('/hooks/telegram', $body, ['X-Telegram-Bot-Api-Secret-Token' => 'secret'])->assertOk();
    $this->assertDatabaseCount('outbox', 1);
    (new SendReply(1, 1))->handle();
    Http::assertSentCount(1);
    $s->rows('conversations')->update(['automation_paused' => 1]);
    $body['update_id'] = 101;
    $this->postJson('/hooks/telegram', $body, ['X-Telegram-Bot-Api-Secret-Token' => 'secret'])->assertOk();
    $this->assertDatabaseCount('outbox', 1);
});

it('imports stock and accepts only signed customer orders at catalog price', function () {
    $this->actingAs(User::factory()->create(['shop_id' => 1, 'role' => 'admin']));
    $csv = UploadedFile::fake()->createWithContent('test.csv', "sku,name,price,stock\nA1,Sample,120,4\n");
    $this->post('/imports', ['type' => 'catalog', 'csv' => $csv])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('products', ['sku' => 'A1']);
    auth()->logout();
    $this->get('/buy/1')->assertForbidden();
    $url = URL::temporarySignedRoute('buy', now()->addDay(), ['shop' => 1]);
    $this->get($url)->assertOk();
    $this->post($url, ['product_id' => 1, 'qty' => 2, 'amount' => 1, 'mobile' => '09123456789', 'name' => 'Test', 'key' => fake()->uuid()])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('orders', ['amount' => 240]);
});

it('fulfills a message once and prevents duplicate delivery and charges', function () {
    $s = new Store(1);
    $chat = $s->apply('conversation', ['channel_kind' => 'تلگرام', 'customer_name' => 'Test', 'last_message' => 'Bag']);
    $product = $s->apply('product', ['name' => 'Bag', 'price' => 120, 'stock' => 1]);
    $data = ['channel_kind' => 'telegram', 'title' => 'Bag', 'amount' => 120, 'conversation_id' => $chat, 'product_id' => $product, 'qty' => 1, 'external_id' => 'order'];
    $id = $s->apply('order', $data);
    expect(fn () => $s->apply('order', ['external_id' => 'other'] + $data))->toThrow(ValidationException::class);
    $key = fake()->uuid();
    $payment = ['id' => $id, 'amount' => 120, 'idempotency_key' => $key, 'receipt_hash' => 'reference'];
    $s->apply('payment', $payment);
    $s->apply('payment', $payment);
    expect(fn () => $s->apply('payment', ['amount' => 60] + $payment))->toThrow(ValidationException::class);
    expect(fn () => $s->apply('payment', ['idempotency_key' => fake()->uuid()] + $payment))->toThrow(ValidationException::class);
    $s->apply('review', ['id' => 1, 'decision' => 'approved']);
    $s->apply('stage', ['id' => $id, 'stage' => 'confirmed']);
    $this->travel(3)->hours();
    $s->apply('stage', ['id' => $id, 'stage' => 'shipped', 'tracking_code' => 't']);
    expect(fn () => $s->apply('stage', ['id' => $id, 'stage' => 'new']))->toThrow(ValidationException::class);
    $s->apply('stage', ['id' => $id, 'stage' => 'delivered']);
    expect(fn () => $s->apply('stage', ['id' => $id, 'stage' => 'delivered']))->toThrow(ValidationException::class);
    $this->assertDatabaseHas('products', ['id' => $product, 'stock' => 0]);
    $this->assertDatabaseHas('reservations', ['status' => 'consumed']);
    $this->assertDatabaseCount('payments', 1);
    expect(Order::ledger(1)->find($id)->balance)->toBe(0);
});
it('accepts only the current signed revision', function () {
    $s = new Store(1);
    $order = $s->apply('order', ['channel_kind' => 'phone', 'title' => 'Bag', 'amount' => 100, 'qty' => 1, 'external_id' => 'a']);
    $s->apply('revise', ['id' => $order, 'title' => 'Large', 'amount' => 200]);
    $url = URL::temporarySignedRoute('approval', now()->addHour(), ['shop' => 1, 'order' => $order, 'version' => 2]);
    $this->get($url)->assertOk();
    $this->post($url)->assertOk();
    $this->post($url)->assertStatus(410);
    $this->assertDatabaseHas('orders', ['id' => $order, 'amount' => 200, 'current_version' => 2]);
});

it('routes WhatsApp and Bale messages by channel even with matching external ids', function () {
    config(['services.social.whatsapp' => 'wa-secret', 'services.social.bale' => 'ba-secret']);
    $wa = ['entry' => [['changes' => [['value' => ['messages' => [['id' => '42', 'from' => '123', 'text' => ['body' => 'hello']]]]]]]]];
    $this->postJson('/hooks/whatsapp', $wa, ['X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', json_encode($wa), 'wa-secret')])->assertOk();
    $ba = ['update_id' => 42, 'message' => ['chat' => ['id' => 123], 'text' => 'hello']];
    $this->postJson('/hooks/bale', $ba, ['X-Webhook-Secret' => 'ba-secret'])->assertOk();
    $this->assertDatabaseCount('inbox_events', 2)->assertDatabaseCount('conversations', 2);
});
it('does not oversell capacity or lose a booking on failed stock checks', function () {
    $s = new Store(1);
    $slot = ['day' => '2030-01-02', 'stage' => 'delivery', 'capacity' => 1];
    $s->apply('capacity', $slot);
    $data = ['qty' => 1, 'title' => 'Work', 'amount' => 120, 'slot' => 1, 'channel_kind' => 'phone'];
    $s->apply('order', $data + ['external_id' => 'first']);
    expect(fn () => $s->apply('order', $data + ['external_id' => 'second']))->toThrow(ValidationException::class);
    expect(fn () => $s->apply('capacity', ['capacity' => 0] + $slot))->toThrow(ValidationException::class);
    $this->assertDatabaseCount('orders', 1)->assertDatabaseCount('reservations', 1);
});

it('extracts a draft without inventing amounts or persisting an order', function () {
    $this->actingAs(User::factory()->create(['shop_id' => 1, 'role' => 'sales']));
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => json_encode(['title' => 'کیف قرمز', 'amount' => 1, 'name' => 'Unknown'])]]]])]);
    $this->postJson('/api/orders/analyze', ['text' => 'یک کیف قرمز ۲۵۰٬۰۰۰ تومان ۰۹۱۲۳۴۵۶۷۸۹'])->assertOk()->assertJson(['amount' => 250000, 'mobile' => '09123456789', 'name' => '', 'title' => 'کیف قرمز', 'model' => true]);
    $this->assertDatabaseCount('orders', 0);
});

it('sends one private Instagram reply to a matched comment without ordering', function () {
    config(['services.social.instagram' => 'secret', 'services.social.tokens.instagram' => 'test', 'services.social.endpoints.instagram' => 'https://graph.instagram.com/example/messages']);
    Queue::fake();
    Http::fake(['graph.instagram.com/*' => Http::response(['message_id' => 'abc'])]);
    $this->actingAs(User::factory()->create(['shop_id' => 1, 'role' => 'admin']));
    $this->post('/workspace/comment-rule', ['keyword' => 'کیف', 'name' => 'محصول', 'reply_text' => 'سلام', 'match_type' => 'contains', 'media_id' => '555'])->assertSessionHasNoErrors();
    $event = ['entry' => [['id' => 'shop', 'changes' => [['field' => 'comments', 'value' => ['from' => ['id' => 'client'], 'id' => '234', 'media' => ['id' => '555'], 'text' => 'سفارش كيف']]]]]];
    for ($i = 0; $i < 2; $i++) {
        $this->postJson('/hooks/instagram', $event, ['X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', json_encode($event), 'secret')])->assertOk();
    }
    $this->assertDatabaseCount('orders', 0)->assertDatabaseCount('outbox', 1);
    (new SendReply(1, 1))->handle();
    Http::assertSent(fn ($request) => $request['recipient'] === ['comment_id' => '234'] && $request['message']['text'] === 'سلام');
});

it('imports Excel strings and numeric cells and rolls back invalid rows', function () {
    $this->actingAs(User::factory()->create(['shop_id' => 1, 'role' => 'admin']));
    $path = tempnam(sys_get_temp_dir(), 'test-xlsx');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('xl/workbook.xml', '<workbook xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet r:id="r1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships><Relationship Id="r1" Target="/xl/worksheets/sheet1.xml"/></Relationships>');
    $zip->addFromString('xl/sharedStrings.xml', '<sst><si><t>کیف قرمز</t></si></sst>');
    $zip->addFromString('xl/worksheets/sheet1.xml', '<worksheet><sheetData><row><c r="A1"><v>sku</v></c><c r="B1"><v>name</v></c><c r="C1"><v>price</v></c><c r="D1"><v>stock</v></c></row><row><c r="A2" t="inlineStr"><is><t>A12</t></is></c><c r="B2" t="s"><v>0</v></c><c r="C2"><v>800</v></c><c r="D2"><v>4</v></c></row></sheetData></worksheet>');
    $zip->close();
    try {
        $this->post('/imports', ['type' => 'catalog', 'csv' => new UploadedFile($path, 'catalog.xlsx', null, null, true)])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('products', ['sku' => 'A12', 'name' => 'کیف قرمز', 'price' => 800, 'stock' => 4]);
    } finally {
        unlink($path);
    }
    $bad = UploadedFile::fake()->createWithContent('bad.csv', "sku,name,price,stock\nA12,Changed,111,5\nB2,test,5,-2\n");
    $this->post('/imports', ['type' => 'catalog', 'csv' => $bad])->assertSessionHasErrors('stock');
    $this->assertDatabaseHas('products', ['sku' => 'A12', 'price' => 800, 'stock' => 4]);
});

it('keeps a messenger photo private until an operator links it to a matching order', function () {
    Storage::fake('local');
    Queue::fake();
    config(['services.social.telegram' => 'secret', 'services.social.tokens.telegram' => 'test']);
    $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
    Http::fake(['api.telegram.org/bottest/getFile*' => Http::response(['result' => ['file_path' => 'photos/a.png']]), 'api.telegram.org/file/bottest/photos/a.png' => Http::response($image)]);
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'secret'];
    $this->postJson('/hooks/telegram', ['update_id' => 33, 'message' => ['chat' => ['id' => 9], 'photo' => [['file_id' => 'pic']]]], $headers)->assertOk();
    (new ReceivePhoto(1, 1, 'pic'))->handle();
    $this->assertDatabaseCount('payments', 0);
    $this->getJson('/messages/1/photo')->assertUnauthorized();
    $this->actingAs(User::factory()->create(['shop_id' => 1, 'role' => 'sales']));
    $this->get('/messages/1/photo')->assertOk();
    $this->get('/workspace?tab=inbox')->assertOk();
    $s = new Store(1);
    $data = ['title' => 'Bag', 'qty' => 1, 'channel_kind' => 'telegram', 'amount' => 150];
    $s->apply('order', $data + ['external_id' => 'other']);
    $s->apply('order', $data + ['external_id' => 'intended', 'conversation_id' => 1]);
    $body = ['event' => 1, 'amount' => 120, 'idempotency_key' => fake()->uuid()];
    $this->post('/workspace/attach', $body + ['id' => 1])->assertNotFound();
    $this->post('/workspace/attach', $body + ['id' => 2])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('payments', ['order_id' => 2, 'amount' => 120, 'status' => 'pending_review']);
    $this->get('/receipts/1')->assertOk();
});

it('prioritizes explicit Persian fields over incorrect model suggestions', function () {
    $this->actingAs(User::factory()->create(['shop_id' => 1, 'role' => 'sales']));
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => json_encode(['title' => 'سارا رضایی', 'name' => 'محصول'])]]]])]);
    $this->postJson('/api/orders/analyze', ['text' => 'نام مشتری سارا رضایی محصول شال قرمز مبلغ ۲۳۰٬۰۰۰ تومان موبایل ۰۹۱۲۳۴۵۶۷۸۹'])->assertOk()->assertJson(['name' => 'سارا رضایی', 'title' => 'شال قرمز', 'amount' => 230000, 'mobile' => '09123456789']);
});

it('prints only the confirmed version with the remaining balance', function () {
    $this->actingAs(User::factory()->create(['shop_id' => 1, 'role' => 'admin']));
    $s = new Store(1);
    $id = $s->apply('order', ['external_id' => 'test', 'qty' => 1, 'title' => 'Original', 'channel_kind' => 'phone', 'amount' => 1200, 'shipping_fee' => 50]);
    $s->apply('revise', ['id' => $id, 'title' => 'Changed', 'amount' => 2200]);
    $s->apply('payment', ['id' => $id, 'amount' => 200, 'idempotency_key' => fake()->uuid()]);
    $s->apply('review', ['id' => 1, 'decision' => 'approved']);
    $this->get('/orders/1/label')->assertOk()->assertSee('Original')->assertDontSee('Changed')->assertSee('1,050');
    $s->apply('confirm', ['id' => $id, 'version' => 2]);
    $this->get('/orders/1/label')->assertOk()->assertSee('Changed')->assertSee('2,050');
    $this->actingAs(User::factory()->create(['shop_id' => 2, 'role' => 'admin']));
    $this->get('/orders/1/label')->assertNotFound();
});
it('requires explicit reassignment before a second operator can reply', function () {
    Queue::fake();
    config(['services.social.tokens.telegram' => 'test']);
    $s = new Store(1);
    $first = User::factory()->create(['shop_id' => 1, 'role' => 'sales']);
    $second = User::factory()->create(['shop_id' => 1, 'role' => 'sales']);
    $id = $s->add('conversations', ['channel_kind' => 'telegram', 'external_id' => '111', 'customer_name' => 'Test']);
    $data = ['id' => $id, 'body' => 'Hi', 'key' => fake()->uuid()];
    $this->actingAs($first)->post('/workspace/reply', $data)->assertSessionHasNoErrors();
    $this->actingAs($second)->post('/workspace/reply', ['key' => fake()->uuid()] + $data)->assertSessionHasErrors('store');
    $this->assertDatabaseCount('outbox', 1);
    $this->post('/workspace/assign', ['id' => $id, 'owner_user_id' => $second->id, 'status' => 'open', 'next_action' => 'Review'])->assertSessionHasNoErrors();
    $this->post('/workspace/reply', ['key' => fake()->uuid()] + $data)->assertSessionHasNoErrors();
    $this->assertDatabaseCount('outbox', 2);
});

it('renews expired stock only when it is still available', function () {
    $this->actingAs(User::factory()->create(['shop_id' => 1, 'role' => 'sales']));
    $s = new Store(1);
    $product = $s->apply('product', ['name' => 'Bag', 'stock' => 1, 'price' => 120]);
    $data = ['title' => 'Bag', 'amount' => 120, 'channel_kind' => 'phone', 'product_id' => $product, 'qty' => 1];
    $id = $s->apply('order', $data + ['external_id' => 'one']);
    $this->travel(3)->hours();
    $second = $s->apply('order', $data + ['external_id' => 'two']);
    $this->post('/workspace/renew', compact('id'))->assertSessionHasErrors('store');
    $s->apply('stage', ['id' => $second, 'stage' => 'cancelled']);
    $this->post('/workspace/renew', compact('id'))->assertSessionHasNoErrors();
    $this->assertDatabaseHas('reservations', ['order_id' => $id, 'status' => 'active']);
    $this->assertDatabaseCount('orders', 2);
});

it('shows one live follow-up for an overdue order with two receipts and reconciles sales', function () {
    $this->actingAs(User::factory()->create(['shop_id' => 1, 'role' => 'admin']));
    $s = new Store(1);
    $data = ['title' => 'Bag', 'qty' => 1, 'channel_kind' => 'shop', 'amount' => 500];
    $id = $s->apply('order', $data + ['external_id' => 'one', 'due_at' => today()->toDateString()]);
    $cancel = $s->apply('order', $data + ['external_id' => 'two']);
    $s->apply('stage', ['id' => $cancel, 'stage' => 'cancelled']);
    foreach ([200, 300] as $amount) {
        $s->apply('payment', compact('id', 'amount') + ['idempotency_key' => fake()->uuid()]);
    }
    expect(Order::followUps(1)->get())->toHaveCount(1);
    $this->get('/workspace?tab=reports')->assertOk()->assertSee('500');
    $lines = explode("\n", trim($this->get('/api/export.csv')->streamedContent()));
    expect(array_sum(array_map(fn ($line) => (int) str_getcsv($line, ',', '"', '')[7], array_slice($lines, 1))))->toBe(500);
    foreach ([1, 2] as $payment) {
        $s->apply('review', ['id' => $payment, 'decision' => 'approved']);
    }
    $s->apply('stage', ['id' => $id, 'stage' => 'delivered']);
    expect(Order::followUps(1)->get())->toHaveCount(0);
});

it('keeps catalog prices, discounts, variant reservations and return balances consistent', function () {
    $this->actingAs(User::factory()->create(['shop_id' => 1, 'role' => 'admin']));
    $s = new Store(1);
    $bag = $s->apply('product', ['name' => 'Bag', 'price' => 300, 'stock' => 4]);
    $red = $s->apply('variant', ['product_id' => $bag, 'label' => 'Red', 'price' => 350, 'stock' => 2]);
    $shirt = $s->apply('product', ['name' => 'Shirt', 'price' => 200, 'stock' => 3]);
    $data = ['qty' => 1, 'channel_kind' => 'instagram', 'title' => 'Bundle', 'external_id' => fake()->uuid(), 'items' => [['product_id' => $shirt, 'qty' => 1], ['product_id' => $bag, 'variant_id' => $red, 'qty' => 2]], 'amount' => 800, 'discount' => 100, 'shipping_fee' => 50];
    $this->post('/workspace/order', $data)->assertSessionHasNoErrors();
    $this->post('/workspace/order', ['external_id' => fake()->uuid()] + $data)->assertSessionHasErrors('store');
    $this->post('/workspace/order', ['external_id' => fake()->uuid(), 'amount' => 1] + $data)->assertSessionHasErrors('store');
    $this->assertDatabaseCount('reservations', 2)->assertDatabaseCount('order_lines', 2);
    $this->get('/workspace?q=1')->assertOk()->assertSee('Red');
    $this->get('/orders/1/label')->assertOk()->assertSee('Red')->assertSee('850');
    $s->apply('revise', ['id' => 1, 'title' => 'Updated', 'amount' => 780]);
    $s->apply('confirm', ['id' => 1, 'version' => 2]);
    $this->assertDatabaseHas('orders', ['discount' => 120]);
    $s->apply('payment', ['id' => 1, 'amount' => 830, 'idempotency_key' => fake()->uuid()]);
    $s->apply('review', ['id' => 1, 'decision' => 'approved']);
    $s->apply('stage', ['id' => 1, 'stage' => 'delivered']);
    $this->assertDatabaseHas('products', ['id' => $bag, 'stock' => 2])->assertDatabaseHas('product_variants', ['id' => $red, 'stock' => 0]);
    $s->apply('return', ['id' => 1, 'reason' => 'Wrong size']);
    expect(fn () => $s->apply('return', ['id' => 1, 'reason' => 'Duplicate']))->toThrow(ValidationException::class);
    $this->assertDatabaseHas('products', ['id' => $bag, 'stock' => 4])->assertDatabaseHas('product_variants', ['id' => $red, 'stock' => 2]);
    expect(Order::ledger(1)->find(1)->balance)->toBe(-830);
    $s->apply('refund', ['id' => 1, 'amount' => 830, 'idempotency_key' => fake()->uuid()]);
    expect(Order::ledger(1)->find(1)->balance)->toBe(0);
});

it('registers a new owner in a separate empty store through Filament', function () {
    $this->get('/admin/register')->assertOk();
    $s = new Store(1);
    $s->apply('order', ['title' => 'Private', 'channel_kind' => 'phone', 'amount' => 250, 'qty' => 1, 'external_id' => 'private']);
    $password = fake()->password(18, 24).'Za3!';
    Livewire::test(RegisterShop::class)->fillForm(['shop_name' => 'Second shop', 'name' => 'Seller', 'email' => 'seller@example.test', 'password' => $password, 'passwordConfirmation' => $password])->call('register')->assertHasNoFormErrors();
    $this->assertAuthenticated();
    $owner = auth()->user();
    expect($owner->role)->toBe('admin')->and($owner->shop_id)->not->toBe(1);
    $this->assertDatabaseHas('shops', ['id' => $owner->shop_id, 'name' => 'Second shop']);
    $this->getJson('/api/dashboard')->assertJsonCount(0, 'orders');
    $this->get('/workspace?tab=inbox')->assertDontSee('/hooks/telegram');
    $this->get('/workspace?tab=team')->assertOk()->assertSee('Second shop');
    $this->post('/workspace/shop', ['name' => 'Renamed'])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('shops', ['id' => $owner->shop_id, 'name' => 'Renamed']);
});

it('isolates encrypted channel credentials and rejects delivery to a different store', function () {
    $shop = DB::table('shops')->insertGetId(['name' => 'Second']);
    $user = User::factory()->create(['shop_id' => $shop, 'role' => 'admin']);
    $settings = ['channel' => 'telegram', 'token' => 'test-token', 'secret' => 'local-only-webhook-test'];
    $this->actingAs($user)->post('/workspace/connection', $settings)->assertSessionHasNoErrors();
    $s = new Store($shop);
    expect($s->rows('settings')->value('value'))->not->toContain('test-token');
    $this->get('/workspace?tab=inbox')->assertSee("/hooks/telegram/$shop")->assertDontSee('test-token');
    $body = ['update_id' => 1, 'message' => ['chat' => ['id' => 3], 'text' => 'hello']];
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => $settings['secret']];
    $this->postJson("/hooks/telegram/$shop", $body, $headers)->assertOk();
    $this->postJson("/hooks/telegram/$shop", $body, ['X-Telegram-Bot-Api-Secret-Token' => 'bad'])->assertForbidden();
    expect($s->rows('conversations')->count())->toBe(1);
    expect((new Store(1))->rows('conversations')->count())->toBe(0);
    $this->post('/workspace/connection', ['channel' => 'telegram', 'disconnect' => 1])->assertSessionHasNoErrors();
    $this->postJson("/hooks/telegram/$shop", $body, $headers)->assertStatus(503);
    $this->actingAs(User::factory()->create(['shop_id' => $shop, 'role' => 'sales']))->post('/workspace/connection', $settings)->assertForbidden();
});

it('allows an admin to requeue a failed reply only once', function () {
    Queue::fake();
    $this->actingAs(User::factory()->create(['shop_id' => 1, 'role' => 'admin']));
    $s = new Store(1);
    $id = $s->add('outbox', ['kind' => 'social', 'entity_id' => 10, 'dedupe_key' => 'failed-1', 'status' => 'failed']);
    $this->post('/workspace/retry', compact('id'))->assertSessionHasNoErrors();
    $this->post('/workspace/retry', compact('id'))->assertSessionHasErrors('store');
    $this->assertDatabaseHas('outbox', ['id' => $id, 'status' => 'pending']);
    Queue::assertPushed(SendReply::class,1);
});
