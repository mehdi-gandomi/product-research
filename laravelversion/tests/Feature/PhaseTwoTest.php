<?php

use App\DailyReport;
use App\EstelamYar;
use App\Models\Order;
use App\Models\User;
use App\PersianText;
use App\Store;
use Database\Seeders\EstelamYarSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;

uses(RefreshDatabase::class);

function estelamModule(int $shop = 1, bool $enable = true): EstelamYar
{
    $module = new EstelamYar(new Store($shop));
    if ($enable) {
        $module->setEnabled(true);
    }

    return $module;
}

function estelamList(EstelamYar $module): int
{
    $list = $module->createList('تأسیسات پارس', 'لیست تابستان');
    $module->upsertItem($list, ['code' => 'SH-102', 'name' => 'شیرآلات اهرمی روشویی', 'price' => 1850000, 'stock' => 24, 'unit' => 'عدد'], 'import');
    $module->upsertItem($list, ['code' => 'SH-205', 'name' => 'شیرآلات اهرمی ظرفشویی', 'price' => 2450000, 'stock' => 16, 'unit' => 'عدد'], 'import');
    $module->upsertItem($list, ['code' => 'PP-50', 'name' => 'لوله پلی‌پروپیلن ۵۰', 'price' => 320000, 'stock' => 400, 'unit' => 'متر'], 'import');

    return $list;
}

it('normalizes Persian and Arabic text, digits, ZWNJ and codes for search', function () {
    expect(PersianText::normalize('شيرآلات‌ كروم ۱۲٣'))->toBe('شیرالات کروم 123')
        ->and(PersianText::normalize('قطعة'))->toBe('قطعه')
        ->and(PersianText::normalizeCode('SH-102'))->toBe(PersianText::normalizeCode('sh ۱۰۲'))
        ->and(PersianText::parseInteger('۱٬۸۵۰٬۰۰۰ تومان'))->toBe(1850000)
        ->and(PersianText::parseInteger('1850000.0'))->toBe(1850000)
        ->and(PersianText::parseInteger('قیمت توافقی'))->toBeNull();

    $module = estelamModule();
    estelamList($module);
    expect($module->search('sh-۱۰۲')->first()->code)->toBe('SH-102')
        ->and($module->search('شيرآلات روشويي')->first()->code)->toBe('SH-102')
        ->and($module->search('لوله پلی پروپیلن 50')->first()->code)->toBe('PP-50')
        ->and($module->search('شیرآلات')->count())->toBe(2)
        ->and($module->search('کالای ناموجود'))->toBeEmpty();
});

it('previews import errors, applies valid rows and records price history', function () {
    $module = estelamModule();
    $list = $module->createList('تأمین‌کننده', 'لیست اصلی');
    $rows = [
        ['_line' => 2, 'code' => 'A-1', 'name' => 'شیر فلکه', 'price' => '۴۱۰٬۰۰۰', 'stock' => '75', 'unit' => 'عدد'],
        ['_line' => 3, 'code' => 'A-2', 'name' => 'بدون قیمت', 'price' => 'توافقی', 'stock' => '1', 'unit' => ''],
        ['_line' => 4, 'code' => 'a 1', 'name' => 'تکراری', 'price' => '100', 'stock' => '1', 'unit' => ''],
        ['_line' => 5, 'code' => '', 'name' => 'بدون کد', 'price' => '100', 'stock' => '', 'unit' => ''],
    ];
    $preview = $module->previewImport($list, $rows);
    expect($preview['valid'])->toHaveCount(1)
        ->and($preview['valid'][0]['action'])->toBe('create')
        ->and($preview['errors'])->toHaveCount(3)
        ->and(collect($preview['errors'])->pluck('line')->all())->toBe([3, 4, 5]);
    $this->assertDatabaseCount('price_items', 0);

    $result = $module->applyImport($list, $rows);
    expect($result['created'])->toBe(1)->and($result['errors'])->toHaveCount(3);
    $item = DB::table('price_items')->first();
    expect((int) $item->price)->toBe(410000);
    $this->assertDatabaseHas('price_history', [
        'price_item_id' => $item->id, 'old_price' => null, 'new_price' => 410000, 'source' => 'import',
    ]);

    // Re-import with a new price: update + history, same row.
    $again = $module->applyImport($list, [
        ['_line' => 2, 'code' => 'A-1', 'name' => 'شیر فلکه', 'price' => '450000', 'stock' => '70', 'unit' => 'عدد'],
    ]);
    expect($again['updated'])->toBe(1);
    $this->assertDatabaseCount('price_items', 1);
    $this->assertDatabaseHas('price_history', ['old_price' => 410000, 'new_price' => 450000]);
    // Unchanged re-import records no extra history.
    $module->applyImport($list, [
        ['_line' => 2, 'code' => 'A-1', 'name' => 'شیر فلکه', 'price' => '450000', 'stock' => '70', 'unit' => 'عدد'],
    ]);
    $this->assertDatabaseCount('price_history', 2);
});

it('imports an Excel price list with Persian headers', function () {
    $this->actingAs(User::factory()->create(['shop_id' => 1, 'role' => 'admin']));
    $module = estelamModule();
    $list = $module->createList('تأمین‌کننده اکسل', 'لیست اکسل');
    $xlsx = DailyReport::xlsx([
        ['کد کالا', 'نام کالا', 'قیمت', 'موجودی', 'واحد'],
        ['EX-1', 'پمپ آب خانگی', '6900000', '8', 'دستگاه'],
        ['EX-2', 'خراب', 'نامشخص', '1', 'عدد'],
    ]);
    $file = UploadedFile::fake()->createWithContent('prices.xlsx', $xlsx);
    $this->post(route('estelam.import.preview'), ['price_list_id' => $list, 'csv' => $file])
        ->assertRedirect(route('store', ['tab' => 'estelam']));
    $this->get('/workspace?tab=estelam')->assertOk()
        ->assertSee('پمپ آب خانگی')->assertSee(__('shop.estelam.errors_title'));
    $this->post(route('estelam.import.apply'))->assertRedirect(route('store', ['tab' => 'estelam']));
    $this->assertDatabaseHas('price_items', ['code' => 'EX-1', 'price' => 6900000]);
    $this->assertDatabaseMissing('price_items', ['code' => 'EX-2']);
});

it('keeps previous behaviour while the module is off', function () {
    Queue::fake();
    Http::preventStrayRequests();
    config(['services.social.telegram' => 'secret', 'services.social.tokens.telegram' => 'test']);
    $store = new Store(1);
    $store->apply('product', ['name' => 'Bag', 'sku' => 'B1', 'price' => 800, 'stock' => 2]);
    $module = estelamModule(enable: false);
    estelamList($module);
    expect($module->enabled())->toBeFalse();

    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'secret'];
    // Old commands still work from the catalog, exactly as before.
    $this->postJson('/hooks/telegram', ['update_id' => 1, 'message' => ['chat' => ['id' => 7], 'text' => 'قیمت B1']], $headers)->assertOk();
    $this->assertDatabaseHas('outbox', ['kind' => 'social']);
    expect(DB::table('outbox')->value('payload'))->toContain('Bag');
    $this->postJson('/hooks/telegram', ['update_id' => 2, 'message' => ['chat' => ['id' => 7], 'text' => 'سفارش B1']], $headers)->assertOk();
    $this->assertDatabaseHas('orders', ['title' => 'Bag', 'amount' => 800]);
    // The new inquiry command and price list stay silent while off.
    $this->postJson('/hooks/telegram', ['update_id' => 3, 'message' => ['chat' => ['id' => 7], 'text' => 'استعلام SH-102']], $headers)->assertOk();
    $this->postJson('/hooks/telegram', ['update_id' => 4, 'message' => ['chat' => ['id' => 7], 'text' => 'قیمت SH-102']], $headers)->assertOk();
    $this->assertDatabaseCount('price_inquiries', 0);
    $this->assertDatabaseCount('orders', 1);
    // Web inquiry is closed while off; manual order path is untouched.
    $url = URL::temporarySignedRoute('inquiry', now()->addDay(), ['shop' => 1]);
    $this->get($url)->assertNotFound();
    $manual = $store->apply('order', [
        'title' => 'Manual', 'amount' => 500, 'channel_kind' => 'phone',
        'qty' => 1, 'external_id' => 'manual-1',
    ]);
    expect($manual)->toBeGreaterThan(0);
});

it('answers Telegram and Bale inquiries from the list and converts to a reserved order once', function () {
    Queue::fake();
    Http::preventStrayRequests();
    config([
        'services.social.telegram' => 'secret', 'services.social.tokens.telegram' => 'test',
        'services.social.bale' => 'bale-secret', 'services.social.tokens.bale' => 'test',
    ]);
    $module = estelamModule();
    estelamList($module);
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'secret'];

    $this->postJson('/hooks/telegram', ['update_id' => 10, 'message' => ['chat' => ['id' => 9], 'text' => 'قیمت SH-۱۰۲']], $headers)->assertOk();
    $payload = json_decode(DB::table('outbox')->latest('id')->value('payload'), true);
    expect($payload['body'])->toContain('شیرآلات اهرمی روشویی')
        ->toContain('۱٬۸۵۰٬۰۰۰')->toContain('موجودی')->toContain('آخرین به‌روزرسانی')
        ->toContain('سفارش SH-102');
    $this->assertDatabaseHas('price_inquiries', ['status' => 'answered', 'channel_kind' => 'telegram']);

    // Bale uses the same path.
    $this->postJson('/hooks/bale', ['update_id' => 11, 'message' => ['chat' => ['id' => 9], 'text' => 'استعلام لوله پلی‌پروپیلن ۵۰']],
        ['X-Webhook-Secret' => 'bale-secret'])->assertOk();
    $this->assertDatabaseHas('price_inquiries', ['status' => 'answered', 'channel_kind' => 'bale']);

    // Order with Persian quantity, repeated webhook stays one order.
    $orderBody = ['update_id' => 12, 'message' => ['chat' => ['id' => 9], 'text' => 'سفارش SH-102 ۲ عدد']];
    $this->postJson('/hooks/telegram', $orderBody, $headers)->assertOk();
    $this->postJson('/hooks/telegram', $orderBody, $headers)->assertOk();
    $this->assertDatabaseCount('orders', 1);
    $order = DB::table('orders')->first();
    expect((int) $order->amount)->toBe(3700000)
        ->and($order->next_action)->toBe(__('shop.estelam.next_action_deposit'));
    $this->assertDatabaseHas('reservations', ['order_id' => $order->id, 'qty' => 2, 'status' => 'active']);
    $this->assertDatabaseHas('order_lines', ['order_id' => $order->id, 'unit_price' => 1850000, 'qty' => 2]);
    expect(DB::table('order_lines')->value('price_item_id'))->not->toBeNull();
    $this->assertDatabaseHas('price_inquiries', ['status' => 'ordered', 'order_id' => $order->id]);
    // Deposit then balance through the existing payment flow.
    $store = new Store(1);
    $store->apply('payment', ['id' => $order->id, 'amount' => 1000000, 'idempotency_key' => fake()->uuid()]);
    $store->apply('review', ['id' => DB::table('payments')->value('id'), 'decision' => 'approved']);
    expect(Order::ledger(1)->find($order->id)->balance)->toBe(2700000);
});

it('never invents a price: ambiguous and missing inquiries go to a human', function () {
    Queue::fake();
    Http::preventStrayRequests();
    config(['services.social.telegram' => 'secret', 'services.social.tokens.telegram' => 'test']);
    $module = estelamModule();
    estelamList($module);
    // A catalog-only product keeps its old command while the module is on.
    (new Store(1))->apply('product', ['name' => 'Bag', 'sku' => 'B1', 'price' => 800, 'stock' => 1]);
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'secret'];

    $this->postJson('/hooks/telegram', ['update_id' => 20, 'message' => ['chat' => ['id' => 5], 'text' => 'قیمت شیرآلات']], $headers)->assertOk();
    $payload = json_decode(DB::table('outbox')->latest('id')->value('payload'), true);
    expect($payload['body'])->toContain('SH-102')->toContain('SH-205');
    $this->assertDatabaseHas('price_inquiries', ['status' => 'ambiguous', 'result_count' => 2]);

    $this->postJson('/hooks/telegram', ['update_id' => 21, 'message' => ['chat' => ['id' => 5], 'text' => 'سفارش شیرآلات']], $headers)->assertOk();
    $this->assertDatabaseCount('orders', 0);

    $this->postJson('/hooks/telegram', ['update_id' => 22, 'message' => ['chat' => ['id' => 5], 'text' => 'قیمت کالای ناموجود']], $headers)->assertOk();
    $payload = json_decode(DB::table('outbox')->latest('id')->value('payload'), true);
    expect($payload['body'])->toBe(__('shop.estelam.reply_unanswered'));
    $this->assertDatabaseHas('price_inquiries', ['status' => 'unanswered']);

    $this->postJson('/hooks/telegram', ['update_id' => 23, 'message' => ['chat' => ['id' => 5], 'text' => 'قیمت B1']], $headers)->assertOk();
    $payload = json_decode(DB::table('outbox')->latest('id')->value('payload'), true);
    expect($payload['body'])->toContain('Bag');
});

it('price updates never change an existing order snapshot', function () {
    $module = estelamModule();
    $list = estelamList($module);
    $item = $module->search('SH-102')->first();
    $orderId = $module->convert($item->id, 1, 'website', 'convert-key-1');
    // Same key converts once.
    expect($module->convert($item->id, 1, 'website', 'convert-key-1'))->toBe($orderId);
    $this->assertDatabaseCount('orders', 1);

    $module->applyImport($list, [
        ['_line' => 2, 'code' => 'SH-102', 'name' => 'شیرآلات اهرمی روشویی', 'price' => '2100000', 'stock' => '20', 'unit' => 'عدد'],
    ]);
    $this->assertDatabaseHas('orders', ['id' => $orderId, 'amount' => 1850000]);
    $this->assertDatabaseHas('order_lines', ['order_id' => $orderId, 'unit_price' => 1850000]);
    expect($module->search('SH-102')->first()->price)->toBe(2100000);
    $this->assertDatabaseHas('price_history', ['old_price' => 1850000, 'new_price' => 2100000]);
});

it('serves signed web inquiry search and order, and rejects unsigned access', function () {
    $module = estelamModule();
    estelamList($module);
    $this->get('/inquiry/1')->assertForbidden();
    $form = URL::temporarySignedRoute('inquiry', now()->addDay(), ['shop' => 1]);
    $this->get($form)->assertOk()->assertSee(__('shop.estelam.web_title'));
    $search = URL::temporarySignedRoute('inquiry.search', now()->addDay(), ['shop' => 1]);
    $response = $this->post($search, ['q' => 'شيرآلات روشويي', 'key' => fake()->uuid()]);
    $response->assertOk()->assertSee('SH-102')->assertSee(number_format(1850000));
    $this->assertDatabaseHas('price_inquiries', ['channel_kind' => 'website', 'status' => 'answered']);

    $item = $module->search('SH-102')->first();
    $order = URL::temporarySignedRoute('inquiry.order', now()->addDay(), ['shop' => 1]);
    $this->post($order, [
        'price_item_id' => $item->id, 'qty' => 3, 'name' => 'مشتری وب',
        'mobile' => '09123456789', 'key' => fake()->uuid(),
    ])->assertOk()->assertSee(__('shop.estelam.web_registered', ['id' => 1]));
    $this->assertDatabaseHas('orders', ['amount' => 5550000, 'channel_kind' => 'website']);
    $this->assertDatabaseHas('customers', ['mobile' => '09123456789']);
});

it('transcribes voice inquiries for human confirmation and never auto-orders', function () {
    $this->actingAs(User::factory()->create(['shop_id' => 1, 'role' => 'sales']));
    $module = estelamModule();
    estelamList($module);
    Process::fake(['*' => Process::result(output: 'استعلام قیمت شیرآلات اهرمی روشویی چنده')]);
    $audio = UploadedFile::fake()->create('voice.ogg', 20, 'audio/ogg');
    $response = $this->postJson(route('estelam.analyze'), ['audio' => $audio]);
    $response->assertOk()
        ->assertJsonPath('needs_confirmation', true)
        ->assertJsonPath('items.0.code', 'SH-102');
    $this->assertDatabaseCount('orders', 0);
    $this->assertDatabaseHas('price_inquiries', ['status' => 'needs_human']);
    $inquiryId = $response->json('inquiry_id');
    $itemId = $response->json('items.0.id');

    // A human confirms code and quantity in the panel; only then an order exists.
    $this->post(route('estelam.convert'), [
        'price_item_id' => $itemId, 'qty' => 2, 'key' => fake()->uuid(), 'inquiry_id' => $inquiryId,
    ])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('orders', ['amount' => 3700000]);
    $this->assertDatabaseHas('price_inquiries', ['id' => $inquiryId, 'status' => 'ordered']);
});

it('renders the panel tab with toggle, lists, history and unanswered report', function () {
    $admin = User::factory()->create(['shop_id' => 1, 'role' => 'admin']);
    $this->actingAs($admin);
    $module = estelamModule(enable: false);
    $list = estelamList($module);
    $module->setEnabled(true);
    $module->inquire('کالای ناموجود', 'telegram');
    $item = $module->search('SH-102')->first();
    $module->upsertItem($list, ['code' => 'SH-102', 'name' => 'شیرآلات اهرمی روشویی', 'price' => 1900000, 'stock' => 24, 'unit' => 'عدد']);

    $this->get('/workspace?tab=estelam')->assertOk()
        ->assertSee('استعلام‌یار')->assertSee('تأسیسات پارس')
        ->assertSee(__('shop.estelam.unanswered_title'))->assertSee('کالای ناموجود')
        ->assertSee('dir="rtl"', false);
    $this->get('/workspace?tab=estelam&item='.$item->id)->assertOk()
        ->assertSee(__('shop.estelam.history'));
    $this->get('/workspace?tab=estelam&q='.urlencode('شیرآلات'))->assertOk()
        ->assertSee(__('shop.estelam.ambiguous_hint'));

    $inquiry = DB::table('price_inquiries')->where('status', 'unanswered')->first();
    $this->post(route('estelam.inquiries.resolve', $inquiry->id))->assertSessionHasNoErrors();
    $this->assertDatabaseHas('price_inquiries', ['id' => $inquiry->id, 'status' => 'resolved']);

    // Finance can look but cannot toggle or convert.
    $this->actingAs(User::factory()->create(['shop_id' => 1, 'role' => 'finance']));
    $this->get('/workspace?tab=estelam')->assertOk();
    $this->post(route('estelam.toggle'), ['enabled' => 0])->assertForbidden();
    $this->post(route('estelam.convert'), [
        'price_item_id' => $item->id, 'qty' => 1, 'key' => fake()->uuid(),
    ])->assertForbidden();
    expect($module->enabled())->toBeTrue();
});

it('isolates price lists and inquiries per shop', function () {
    $first = estelamModule(1);
    estelamList($first);
    DB::table('shops')->insert(['id' => 2, 'name' => 'فروشگاه دوم']);
    $second = estelamModule(2);
    expect($second->search('SH-102'))->toBeEmpty();
    $second->inquire('SH-102', 'telegram');
    $this->assertDatabaseHas('price_inquiries', ['shop_id' => 2, 'status' => 'unanswered']);
    expect($first->search('SH-102'))->toHaveCount(1);
});

it('seeds the sample facilities price list idempotently', function () {
    (new EstelamYarSeeder)->run();
    (new EstelamYarSeeder)->run();
    $this->assertDatabaseCount('price_lists', 1);
    $this->assertDatabaseCount('price_items', 8);
    $this->assertDatabaseCount('price_history', 8);
    $shop = DB::table('shops')->where('name', 'فروشگاه نمونه استعلام‌یار')->first();
    $module = new EstelamYar(new Store($shop->id));
    expect($module->enabled())->toBeTrue()
        ->and($module->search('شيرآلات')->count())->toBe(2)
        ->and($module->search('PM-900')->first()->name)->toContain('پمپ');
});
