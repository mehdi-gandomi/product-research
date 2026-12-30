<?php

use App\Models\User;
use App\NobatYar;
use App\Store;
use Database\Seeders\NobatYarSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2027-01-04 08:00:00'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function nobatModule(int $shop = 1, bool $enable = true): NobatYar
{
    $module = new NobatYar(new Store($shop));
    if ($enable) {
        $module->setEnabled(true);
    }

    return $module;
}

/** One deposit service, one free service, one provider working every day. */
function salonCatalog(NobatYar $module): array
{
    $haircut = $module->createService('کوتاهی و براشینگ', 45, 450000, 100000);
    $consult = $module->createService('مشاورهٔ رایگان', 15, 0, 0);
    $sara = $module->createProvider('سارا محمدی', '09120000001');
    foreach (range(0, 6) as $weekday) {
        $module->addShift($sara, $weekday, '09:00', '17:00');
    }

    return [$haircut, $consult, $sara];
}

function bookSlot(NobatYar $module, int $service, int $provider, string $startsAt, array $extra = []): object
{
    return $module->book($extra + [
        'service_id' => $service, 'provider_id' => $provider,
        'starts_at' => $startsAt, 'customer_name' => 'مشتری تست',
        'mobile' => '09123456789', 'channel' => 'website',
    ]);
}

function telegramConfig(): void
{
    config([
        'services.social.telegram' => 'secret',
        'services.social.tokens.telegram' => 'test',
        'services.social.bale' => 'bale-secret',
        'services.social.tokens.bale' => 'bale-test',
    ]);
    Queue::fake();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true]),
        'tapi.bale.ai/*' => Http::response(['ok' => true])]);
}

function telegramPost($test, int $updateId, string $text, string $channel = 'telegram')
{
    $secret = $channel === 'telegram' ? 'secret' : 'bale-secret';

    return $test->postJson("/hooks/$channel", [
        'update_id' => $updateId,
        'message' => ['chat' => ['id' => 777], 'text' => $text],
    ], ['X-Telegram-Bot-Api-Secret-Token' => $secret]);
}

it('keeps the previous behaviour while Nobat Yar is off', function () {
    telegramConfig();
    $module = nobatModule(enable: false);
    salonCatalog($module);
    $module->store->apply('product', ['name' => 'Bag', 'sku' => 'B1', 'price' => 800, 'stock' => 1]);
    expect($module->enabled())->toBeFalse();

    // Public booking page is closed and «نوبت» is not answered.
    $this->get(URL::temporarySignedRoute('booking.form', now()->addDay(), ['shop' => 1]))
        ->assertNotFound();
    telegramPost($this, 1, 'نوبت')->assertOk();
    $this->assertDatabaseCount('booking_sessions', 0)->assertDatabaseCount('bookings', 0)
        ->assertDatabaseCount('outbox', 0);

    // The old order command still works exactly as before.
    telegramPost($this, 2, 'سفارش B1')->assertOk();
    $this->assertDatabaseCount('orders', 1);
});

it('offers slots from shifts and blocks overlapping bookings', function () {
    $module = nobatModule();
    [$haircut, , $sara] = salonCatalog($module);

    $slots = $module->slots($haircut, $sara, Carbon::parse('2027-01-05'));
    expect($slots->first()->format('H:i'))->toBe('09:00')
        ->and($slots)->toHaveCount(10); // 09:00–17:00 in 45-minute steps

    $booking = bookSlot($module, $haircut, $sara, '2027-01-05 09:00');
    expect($booking->status)->toBe('pending_deposit')
        ->and($booking->deposit_status)->toBe('pending')
        ->and($module->slots($haircut, $sara, Carbon::parse('2027-01-05'))
            ->map->format('H:i'))->not->toContain('09:00');

    // Same slot and an overlapping start are both refused.
    expect(fn () => bookSlot($module, $haircut, $sara, '2027-01-05 09:00'))
        ->toThrow(ValidationException::class);
    expect(fn () => bookSlot($module, $haircut, $sara, '2027-01-05 09:15'))
        ->toThrow(ValidationException::class);
    // Outside working hours and in the past are refused too.
    expect(fn () => bookSlot($module, $haircut, $sara, '2027-01-05 18:00'))
        ->toThrow(ValidationException::class);
    expect(fn () => bookSlot($module, $haircut, $sara, '2027-01-04 07:00'))
        ->toThrow(ValidationException::class);
    $this->assertDatabaseCount('bookings', 1);

    // The partial unique index is the hard guard for a racing request.
    expect(fn () => DB::table('bookings')->insert([
        'shop_id' => 1, 'service_id' => $haircut, 'provider_id' => $sara,
        'customer_name' => 'رقیب', 'mobile' => '09120000009', 'channel' => 'website',
        'starts_at' => '2027-01-05 09:00:00', 'ends_at' => '2027-01-05 09:45:00',
        'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('confirms a no-deposit booking immediately and frees an unpaid slot after the deadline', function () {
    $module = nobatModule();
    [$haircut, $consult, $sara] = salonCatalog($module);

    $free = bookSlot($module, $consult, $sara, '2027-01-05 09:00');
    expect($free->status)->toBe('confirmed')->and($free->deposit_status)->toBe('none');

    $held = bookSlot($module, $haircut, $sara, '2027-01-05 10:00');
    expect($held->deposit_due_at)->not->toBeNull();
    Carbon::setTestNow(Carbon::parse('2027-01-04 10:01:00')); // past the 120-minute deadline
    expect($module->expireUnpaid())->toBe(1)
        ->and($module->booking($held->id)->status)->toBe('expired');
    // The freed slot can be booked again.
    $again = bookSlot($module, $haircut, $sara, '2027-01-05 10:00');
    expect($again->status)->toBe('pending_deposit');
});

it('pays the deposit through the panel gateway and verifies server-side', function () {
    $module = nobatModule();
    [$haircut, , $sara] = salonCatalog($module);
    $module->savePaymentSettings([
        'gateway_url' => 'https://gateway.example/pay',
        'gateway_verify_url' => 'https://gateway.example/verify',
        'gateway_key' => 'panel-secret-key',
    ]);
    // The key is stored encrypted, never in plain text.
    $stored = DB::table('settings')->where('key', 'nobatyar.payment')->value('value');
    expect($stored)->not->toContain('panel-secret-key');

    Http::fake([
        'gateway.example/pay' => Http::response(['url' => 'https://gateway.example/checkout/abc', 'ref' => 'ref-1']),
        'gateway.example/verify' => Http::response(['ok' => true]),
    ]);
    $booking = bookSlot($module, $haircut, $sara, '2027-01-05 09:00');
    expect($module->gatewayLink($booking->id))->toBe('https://gateway.example/checkout/abc')
        ->and($module->booking($booking->id)->payment_ref)->toBe('ref-1');

    // Callback confirms only after the gateway itself verifies.
    $this->get('/book/1/'.$booking->id.'/callback?ref=ref-1')->assertRedirect();
    $paid = $module->booking($booking->id);
    expect($paid->status)->toBe('confirmed')->and($paid->deposit_status)->toBe('paid')
        ->and($paid->payment_method)->toBe('gateway');
    Http::assertSent(fn ($request) => str_contains($request->url(), '/verify')
        && $request['amount'] === 100000);
});

it('takes a card-to-card receipt, holds the slot under review, and approves it in the panel', function () {
    Storage::fake('local');
    $module = nobatModule();
    [$haircut, , $sara] = salonCatalog($module);
    $module->savePaymentSettings(['card_number' => '6037000000000000', 'card_holder' => 'سالن نمونه']);

    $booking = bookSlot($module, $haircut, $sara, '2027-01-05 09:00');
    $receiptUrl = URL::temporarySignedRoute('booking.receipt', now()->addDay(), ['shop' => 1, 'booking' => $booking->id]);
    $this->post($receiptUrl, ['proof' => UploadedFile::fake()->image('receipt.jpg')])->assertRedirect();
    expect($module->booking($booking->id)->deposit_status)->toBe('review');

    // Under review the slot stays held past the deposit deadline.
    Carbon::setTestNow(Carbon::parse('2027-01-04 12:00:00'));
    expect($module->expireUnpaid())->toBe(0);

    $this->actingAs(User::factory()->create(['shop_id' => 1, 'role' => 'finance']));
    $this->post(route('nobat.bookings.action', $booking->id), ['action' => 'approve'])
        ->assertSessionHasNoErrors();
    $paid = $module->booking($booking->id);
    expect($paid->status)->toBe('confirmed')->and($paid->deposit_status)->toBe('paid')
        ->and($paid->payment_method)->toBe('card_to_card');

    // A rejected receipt returns to pending with a fresh deadline.
    $second = bookSlot($module, $haircut, $sara, '2027-01-05 10:00');
    $module->submitReceipt($second->id, 'file-'.str_repeat('a', 64));
    $module->reviewDeposit($second->id, false);
    expect($module->booking($second->id)->deposit_status)->toBe('pending')
        ->and($module->booking($second->id)->receipt_hash)->toBeNull();
});

it('applies the cancellation policy to the deposit and notifies both sides', function () {
    telegramConfig();
    $module = nobatModule();
    [$haircut, , $sara] = salonCatalog($module);
    $module->savePolicy(24, 50, 120, 24, 'messenger');
    $chat = $module->store->add('conversations', [
        'channel_kind' => 'telegram', 'external_id' => '777',
        'customer_name' => 'مشتری', 'last_message' => 'نوبت', 'status' => 'open',
        'updated_at' => now(),
    ]);

    // Early cancellation: full refund.
    $early = bookSlot($module, $haircut, $sara, '2027-01-07 09:00', ['conversation_id' => $chat]);
    $module->submitReceipt($early->id, 'file-'.str_repeat('b', 64));
    $module->reviewDeposit($early->id, true);
    $cancelled = $module->cancel($early->id, 'customer');
    expect($cancelled->status)->toBe('cancelled')
        ->and($cancelled->refund_amount)->toBe(100000)
        ->and($cancelled->deposit_status)->toBe('refunded');
    // Customer got the cancellation on messenger; the slot is free again.
    expect(DB::table('outbox')->where('dedupe_key', 'like', 'nobat:'.$early->id.':cancelled%')->exists())->toBeTrue();
    expect($module->slots($haircut, $sara, Carbon::parse('2027-01-07'))->map->format('H:i'))->toContain('09:00');

    // Late cancellation (inside 24 hours): half the deposit is kept.
    $late = bookSlot($module, $haircut, $sara, '2027-01-04 10:00');
    $module->submitReceipt($late->id, 'file-'.str_repeat('c', 64));
    $module->reviewDeposit($late->id, true);
    $cancelledLate = $module->cancel($late->id, 'customer');
    expect($cancelledLate->refund_amount)->toBe(50000)
        ->and($cancelledLate->deposit_status)->toBe('forfeited');
    expect($module->report()['deposit_forfeited'])->toBe(50000)
        ->and($module->report()['cancelled'])->toBe(2);
});

it('sends each reminder once per booking per day on the configured channel', function () {
    telegramConfig();
    $module = nobatModule();
    [, $consult, $sara] = salonCatalog($module);
    $chat = $module->store->add('conversations', [
        'channel_kind' => 'telegram', 'external_id' => '777',
        'customer_name' => 'مشتری', 'last_message' => 'نوبت', 'status' => 'open',
        'updated_at' => now(),
    ]);
    bookSlot($module, $consult, $sara, '2027-01-04 10:00', ['conversation_id' => $chat]);

    expect($module->sendReminders())->toBe(1)
        ->and($module->sendReminders())->toBe(0);
    $this->assertDatabaseCount('booking_reminders', 1);
    expect(DB::table('outbox')->where('dedupe_key', 'like', 'nobat:%:reminder:%')->count())->toBe(1);

    // SMS channel: one HTTP call, still once.
    $module->savePolicy(24, 50, 120, 24, 'sms');
    $module->savePaymentSettings(['sms_url' => 'https://sms.example/send', 'sms_key' => 'sms-key', 'sms_sender' => '1000']);
    Http::fake(['sms.example/*' => Http::response(['ok' => true])]);
    bookSlot($module, $consult, $sara, '2027-01-04 11:00', ['mobile' => '09120000003']);
    // Both upcoming bookings get their one SMS for today, then no more.
    expect($module->sendReminders())->toBe(2)
        ->and($module->sendReminders())->toBe(0);
    Http::assertSentCount(2);
});

it('books through the Telegram and Bale numbered flow and cancels by command', function () {
    telegramConfig();
    $module = nobatModule();
    salonCatalog($module);
    $module->savePaymentSettings(['card_number' => '6037000000000000', 'card_holder' => 'سالن نمونه']);

    telegramPost($this, 1, 'نوبت')->assertOk();
    telegramPost($this, 2, '2')->assertOk(); // service (کوتاهی, after مشاوره in name order)
    telegramPost($this, 3, '1')->assertOk(); // provider
    telegramPost($this, 4, '1')->assertOk(); // day
    telegramPost($this, 5, '1')->assertOk(); // slot
    telegramPost($this, 6, '09123456789')->assertOk(); // mobile
    $booking = DB::table('bookings')->sole();
    expect($booking->status)->toBe('pending_deposit')
        ->and($booking->channel)->toBe('telegram')
        ->and($booking->mobile)->toBe('09123456789');
    $lastReply = json_decode(DB::table('outbox')->latest('id')->first()->payload)->body;
    expect($lastReply)->toContain(__('shop.nobat.chat.booked', ['summary' => '']))
        ->toContain('6037000000000000');
    $this->assertDatabaseCount('booking_sessions', 0);

    telegramPost($this, 7, 'لغو نوبت '.$booking->id)->assertOk();
    expect(DB::table('bookings')->sole()->status)->toBe('cancelled');

    // Bale runs the same flow on its own webhook.
    telegramPost($this, 8, 'نوبت', 'bale')->assertOk();
    $this->assertDatabaseCount('booking_sessions', 1);
});

it('serves the public Persian RTL booking page and registers a booking', function () {
    $module = nobatModule();
    [$haircut, , $sara] = salonCatalog($module);
    $module->savePaymentSettings(['card_number' => '6037000000000000', 'card_holder' => 'سالن نمونه']);

    $formUrl = URL::temporarySignedRoute('booking.form', now()->addDay(), ['shop' => 1]);
    $this->get($formUrl)->assertOk()->assertSee('کوتاهی و براشینگ')->assertSee('dir="rtl"', false);

    $slotsUrl = URL::temporarySignedRoute('booking.slots', now()->addDay(), ['shop' => 1]);
    $this->post($slotsUrl, ['service_id' => $haircut, 'provider_id' => $sara, 'day' => '2027-01-05'])
        ->assertOk()->assertSee('09:00');

    $bookUrl = URL::temporarySignedRoute('booking.store', now()->addDay(), ['shop' => 1]);
    $response = $this->post($bookUrl, [
        'service_id' => $haircut, 'provider_id' => $sara, 'starts_at' => '2027-01-05 09:00',
        'customer_name' => 'مشتری وب', 'mobile' => '09123456789', 'key' => (string) Str::uuid(),
    ]);
    $booking = DB::table('bookings')->sole();
    $response->assertRedirect();
    $this->get(URL::temporarySignedRoute('booking.status', now()->addDay(), ['shop' => 1, 'booking' => $booking->id]))
        ->assertOk()->assertSee(__('shop.nobat.deposit_pending_note'))->assertSee('6037000000000000');
});

it('runs the panel tab: catalog, manual booking, no-show and report', function () {
    $this->actingAs(User::factory()->create(['shop_id' => 1, 'role' => 'admin']));
    $this->post(route('nobat.toggle'), ['enabled' => 1])->assertSessionHasNoErrors();
    $this->get('/workspace?tab=nobat')->assertOk()->assertSee(__('shop.nobat.title'));

    $this->post(route('nobat.services.store'), [
        'name' => 'مشاوره', 'duration_min' => 30, 'price' => 0, 'deposit_amount' => 0,
    ])->assertSessionHasNoErrors();
    $this->post(route('nobat.providers.store'), ['name' => 'سارا'])->assertSessionHasNoErrors();
    $service = DB::table('booking_services')->sole();
    $provider = DB::table('booking_providers')->sole();
    foreach (range(0, 6) as $weekday) {
        $this->post(route('nobat.shifts.store'), [
            'provider_id' => $provider->id, 'weekday' => $weekday,
            'starts_at' => '09:00', 'ends_at' => '17:00',
        ])->assertSessionHasNoErrors();
    }
    $this->post(route('nobat.bookings.store'), [
        'service_id' => $service->id, 'provider_id' => $provider->id,
        'starts_at' => '2027-01-05T09:00', 'customer_name' => 'مشتری حضوری',
        'mobile' => '09123456789', 'key' => (string) Str::uuid(),
    ])->assertSessionHasNoErrors();
    $booking = DB::table('bookings')->sole();
    expect($booking->status)->toBe('confirmed');

    $this->post(route('nobat.bookings.action', $booking->id), ['action' => 'no_show'])
        ->assertSessionHasNoErrors();
    expect(DB::table('bookings')->sole()->status)->toBe('no_show');
    $this->get('/workspace?tab=nobat')->assertOk()->assertSee(__('shop.nobat.report_title'));
});

it('reschedules with overlap protection and notifies the customer', function () {
    telegramConfig();
    $module = nobatModule();
    [, $consult, $sara] = salonCatalog($module);
    $chat = $module->store->add('conversations', [
        'channel_kind' => 'telegram', 'external_id' => '777',
        'customer_name' => 'مشتری', 'last_message' => 'نوبت', 'status' => 'open',
        'updated_at' => now(),
    ]);
    $first = bookSlot($module, $consult, $sara, '2027-01-05 09:00', ['conversation_id' => $chat]);
    bookSlot($module, $consult, $sara, '2027-01-05 10:00', ['mobile' => '09120000004']);

    expect(fn () => $module->reschedule($first->id, Carbon::parse('2027-01-05 10:00')))
        ->toThrow(ValidationException::class);
    $moved = $module->reschedule($first->id, Carbon::parse('2027-01-05 11:00'));
    expect(substr((string) $moved->starts_at, 11, 5))->toBe('11:00');
    expect(DB::table('outbox')->where('dedupe_key', 'like', 'nobat:'.$first->id.':changed%')->exists())->toBeTrue();
});

it('seeds the sample salon idempotently from the ready-made file', function () {
    (new NobatYarSeeder)->run();
    (new NobatYarSeeder)->run();
    $shop = DB::table('shops')->where('name', 'سالن زیبایی نمونه')->sole();
    expect(DB::table('booking_services')->where('shop_id', $shop->id)->count())->toBe(4)
        ->and(DB::table('booking_providers')->where('shop_id', $shop->id)->count())->toBe(2)
        ->and(DB::table('booking_shifts')->where('shop_id', $shop->id)->count())->toBe(12)
        ->and((new NobatYar(new Store($shop->id)))->enabled())->toBeTrue();
});

it('keeps the previous order path intact while Nobat Yar is on', function () {
    telegramConfig();
    $module = nobatModule();
    salonCatalog($module);
    $module->store->apply('product', ['name' => 'Bag', 'sku' => 'B1', 'price' => 800, 'stock' => 5]);

    telegramPost($this, 1, 'قیمت B1')->assertOk();
    telegramPost($this, 2, 'سفارش B1')->assertOk();
    $this->assertDatabaseCount('orders', 1)->assertDatabaseCount('bookings', 0);
    $order = DB::table('orders')->sole();
    $module->store->apply('payment', [
        'id' => $order->id, 'amount' => 800, 'idempotency_key' => (string) Str::uuid(),
    ]);
    expect(DB::table('payments')->sole()->status)->toBe('pending_review');
});
