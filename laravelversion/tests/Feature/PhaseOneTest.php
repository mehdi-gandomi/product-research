<?php

use App\DailyReport;
use App\Jobs\SendFollowUpReminders;
use App\Models\Order;
use App\Models\User;
use App\Store;
use Database\Seeders\DemoShopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

function flattenLangKeys(array $values, string $prefix = ''): array
{
    $keys = [];
    foreach ($values as $key => $value) {
        $name = $prefix === '' ? (string) $key : $prefix.'.'.$key;
        $keys = array_merge($keys, is_array($value) ? flattenLangKeys($value, $name) : [$name]);
    }

    return $keys;
}

it('keeps fa and en language keys in parity with fa as the default locale', function () {
    foreach (['shop', 'validation', 'auth'] as $file) {
        $fa = flattenLangKeys(require lang_path("fa/$file.php"));
        $en = flattenLangKeys(require lang_path("en/$file.php"));
        expect(array_diff($fa, $en))->toBeEmpty()
            ->and(array_diff($en, $fa))->toBeEmpty();
    }
    expect(config('app.locale'))->toBe('fa')
        ->and(__('shop.app.name'))->toBe('سفارش‌یار')
        ->and(Order::stageLabel('preparing'))->toBe('آماده‌سازی');
    app()->setLocale('en');
    expect(__('shop.app.name'))->toBe('Sefaresh Yar')
        ->and(Order::stageLabel('preparing'))->toBe('Preparing');
});

it('renders the Persian RTL landing with real login and register links and no invite gate', function () {
    $this->get('/')->assertOk()
        ->assertSee('dir="rtl"', false)
        ->assertSee('/landing.css', false)
        ->assertSee('هیچ سفارشی در دایرکت')
        ->assertSee('استعلام‌یار')->assertSee('دایرکت‌یار')->assertSee('نوبت‌یار')->assertSee('فروش‌یار دادبان')
        ->assertSee('href="/admin/login"', false)
        ->assertSee('href="/admin/register"', false)
        ->assertSee('پرسش‌های متداول');
    $this->get('/admin/login')->assertOk();
    $this->get('/admin/register')->assertOk();
});

it('gives every open order a next action and shows the status board', function () {
    $user = User::factory()->create(['shop_id' => 1, 'role' => 'sales']);
    $this->actingAs($user);
    $store = new Store(1);
    $id = $store->apply('order', [
        'title' => 'Board order', 'amount' => 500, 'channel_kind' => 'instagram',
        'qty' => 1, 'external_id' => 'board-1', 'due_at' => today()->subDay()->toDateString(),
    ]);
    expect(DB::table('orders')->where('id', $id)->value('next_action'))->not->toBeEmpty();

    $this->get('/workspace?tab=board')->assertOk()
        ->assertSee('برد وضعیت')->assertSee('Board order')->assertSee('عقب‌افتاده');

    // Moving stage without a typed next action keeps one (default for the stage).
    $this->post('/workspace/stage', ['id' => $id, 'stage' => 'confirmed', 'next_action' => ''])
        ->assertSessionHasNoErrors();
    expect(DB::table('orders')->where('id', $id)->value('next_action'))
        ->toBe(Order::defaultNextAction('new'));

    // A typed next action and due date are stored.
    $this->post('/workspace/stage', [
        'id' => $id, 'stage' => 'preparing', 'next_action' => 'بسته‌بندی امروز',
        'due_at' => today()->addDay()->toDateString(),
    ])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('orders', ['id' => $id, 'next_action' => 'بسته‌بندی امروز']);

    // Another shop never sees this order on its board.
    $this->actingAs(User::factory()->create(['shop_id' => 2, 'role' => 'admin']));
    $this->get('/workspace?tab=board')->assertOk()->assertDontSee('Board order');
});

it('sends one panel reminder per overdue order per day and none for closed orders', function () {
    $owner = User::factory()->create(['shop_id' => 1, 'role' => 'sales']);
    User::factory()->create(['shop_id' => 2, 'role' => 'admin']);
    $store = new Store(1);
    $overdue = $store->apply('order', [
        'title' => 'Overdue', 'amount' => 300, 'channel_kind' => 'telegram', 'qty' => 1,
        'external_id' => 'overdue-1', 'due_at' => today()->subDays(2)->toDateString(),
    ]);
    DB::table('orders')->where('id', $overdue)->update(['owner_user_id' => $owner->id]);
    $closed = $store->apply('order', [
        'title' => 'Closed overdue', 'amount' => 100, 'channel_kind' => 'telegram', 'qty' => 1,
        'external_id' => 'overdue-2', 'due_at' => today()->subDay()->toDateString(),
    ]);
    $store->apply('stage', ['id' => $closed, 'stage' => 'cancelled']);

    expect((new SendFollowUpReminders)->handle())->toBe(1);
    expect((new SendFollowUpReminders)->handle())->toBe(0);
    expect(DB::table('notifications')->count())->toBe(1)
        ->and(DB::table('notifications')->value('notifiable_id'))->toBe($owner->id);
    $this->artisan('shop:follow-ups')->assertSuccessful();
    expect(DB::table('notifications')->count())->toBe(1);
});

it('extracts an editable draft with channel, quantity and catalog product without persisting', function () {
    $this->actingAs(User::factory()->create(['shop_id' => 1, 'role' => 'sales']));
    $store = new Store(1);
    $product = $store->apply('product', ['name' => 'شال قرمز', 'price' => 230000, 'stock' => 5]);
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => '{"title":"","name":""}']]]])]);
    $this->postJson('/api/orders/analyze', [
        'text' => 'از اینستاگرام پیام می‌دم، نام مشتری سارا رضایی، محصول شال قرمز، ۲ عدد، مبلغ ۴۶۰٬۰۰۰ تومان، موبایل ۰۹۱۲۳۴۵۶۷۸۹',
    ])->assertOk()->assertJson([
        'title' => 'شال قرمز', 'name' => 'سارا رضایی', 'amount' => 460000,
        'mobile' => '09123456789', 'qty' => 2, 'channel_kind' => 'instagram', 'product_id' => $product,
    ]);
    $this->assertDatabaseCount('orders', 0);

    // The manual path still works exactly as before.
    $this->post('/workspace/order', [
        'external_id' => fake()->uuid(), 'title' => 'Manual', 'amount' => 100,
        'channel_kind' => 'phone', 'qty' => 1,
    ])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('orders', ['title' => 'Manual']);
});

it('builds the daily report and exports CSV and Excel for the own shop only', function () {
    $this->actingAs(User::factory()->create(['shop_id' => 1, 'role' => 'admin']));
    $store = new Store(1);
    $today = $store->apply('order', [
        'title' => 'Today order', 'amount' => 700, 'channel_kind' => 'instagram', 'qty' => 1,
        'external_id' => 'daily-1', 'due_at' => today()->subDay()->toDateString(),
    ]);
    $store->apply('payment', ['id' => $today, 'amount' => 200, 'idempotency_key' => fake()->uuid()]);
    $store->apply('review', ['id' => 1, 'decision' => 'approved']);
    (new Store(2))->apply('order', [
        'title' => 'Other shop order', 'amount' => 999, 'channel_kind' => 'telegram', 'qty' => 1,
        'external_id' => 'daily-other',
    ]);

    $summary = (new DailyReport(1))->summary();
    expect($summary['today_count'])->toBe(1)
        ->and($summary['today_sales'])->toBe(700)
        ->and($summary['today_payments'])->toBe(200)
        ->and($summary['outstanding_total'])->toBe(500)
        ->and($summary['overdue']->count())->toBe(1);

    $this->get('/workspace?tab=reports')->assertOk()->assertSee('گزارش روزانه')->assertSee('Today order');

    $csv = $this->get('/api/reports/daily.csv')->assertOk()->streamedContent();
    expect($csv)->toContain('Today order')->not->toContain('Other shop order');

    $excel = $this->get('/api/reports/daily.xlsx')->assertOk();
    expect($excel->headers->get('Content-Type'))->toContain('spreadsheetml.sheet');
    $path = tempnam(sys_get_temp_dir(), 'daily-test-');
    file_put_contents($path, $excel->getContent());
    $zip = new ZipArchive;
    $zip->open($path);
    $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();
    unlink($path);
    expect($sheet)->toContain('Today order')->not->toContain('Other shop order');

    auth()->logout();
    $this->get('/api/reports/daily.csv')->assertUnauthorized();
});

it('seeds the demo shop from the ready-made file idempotently', function () {
    (new DemoShopSeeder)->run();
    (new DemoShopSeeder)->run();
    expect(DB::table('products')->where('sku', 'DEMO-BAG')->count())->toBe(1)
        ->and(DB::table('orders')->where('external_id', 'like', 'demo-order-%')->count())->toBe(3)
        ->and(DB::table('orders')->where('external_id', 'demo-order-1')->value('next_action'))->not->toBeEmpty();
});
