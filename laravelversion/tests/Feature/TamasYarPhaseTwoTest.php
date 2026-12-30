<?php

use App\Models\User;
use App\Modules\TamasYar\TamasYar;
use App\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Monday 2027-01-04 10:00, inside default business hours.
    Carbon::setTestNow(Carbon::parse('2027-01-04 10:00:00'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function tamas2Module(): TamasYar
{
    $module = new TamasYar(1);
    $module->setEnabled(true);
    $module->saveMessagingPolicy('فروشگاه نمونه', 'https://example.test/shop', false, 'sms', 2);
    $module->saveTemplate('پیگیری اول', 'sms',
        'سلام {name}، از {shop} تماس گرفتیم و پاسخگو نبودیم؛ شمارهٔ شما {number} ثبت شد: {link}');

    return $module;
}

it('renders and edits templates with variables, sending mock by default', function () {
    $module = tamas2Module();
    $call = $module->ingest(['caller_number' => '09123456789', 'caller_name' => 'سارا'], 'manual')['call'];

    $message = $module->sendMessage((int) $call->id);
    expect($message->status)->toBe('mock')
        ->and($message->channel)->toBe('sms')
        ->and($message->body)->toContain('سلام سارا')->toContain('فروشگاه نمونه')
        ->toContain('09123456789')->toContain('https://example.test/shop')
        ->and($module->call((int) $call->id)->status)->toBe('in_progress')
        ->and($module->call((int) $call->id)->first_response_at)->not->toBeNull()
        ->and($module->messages((int) $call->id))->toHaveCount(1);

    // Templates are editable per channel; the edited text is what sends.
    $template = $module->templates()->first();
    $module->updateTemplate((int) $template->id, 'پیگیری واتساپ', 'whatsapp', 'سلام از {shop}');
    $second = $module->sendMessage((int) $call->id, (int) $template->id);
    expect($second->channel)->toBe('whatsapp')->and($second->body)->toBe('سلام از فروشگاه نمونه');

    // No active template for a channel is a logged skip, not a crash.
    $skipped = $module->sendMessage((int) $call->id, channel: 'bale');
    expect($skipped->status)->toBe('skipped')->and($skipped->detail)->toBe('no_template');
});

it('sends for real only with panel keys, encrypted, and logs the result', function () {
    Http::fakeSequence('https://sms.example.test/*')->push(['ok' => true], 200)->push('no', 500);
    $module = tamas2Module();
    $call = $module->ingest(['caller_number' => '09123456789'], 'manual')['call'];

    // No keys: mock, and no HTTP request leaves.
    expect($module->sendMessage((int) $call->id)->status)->toBe('mock');
    Http::assertNothingSent();

    $module->saveMessengerSettings([
        'sms_url' => 'https://sms.example.test/send',
        'sms_key' => 'panel-key-123',
        'sms_sender' => '5000',
    ]);
    $row = DB::table('tamasyar_settings')->where('key', 'tamasyar.messenger')->first();
    expect($row->value)->not->toContain('panel-key-123')
        ->and($module->channelConfigured('sms'))->toBeTrue()
        ->and($module->channelConfigured('telegram'))->toBeFalse();

    $sent = $module->sendMessage((int) $call->id);
    expect($sent->status)->toBe('sent')->and($sent->detail)->toBe('http_200');
    Http::assertSent(fn ($request) => $request['to'] === '09123456789'
        && $request['api_key'] === 'panel-key-123' && $request['sender'] === '5000');

    // A failing provider is logged as failed, never thrown at the panel.
    $failed = $module->sendMessage((int) $call->id);
    expect($failed->status)->toBe('failed')->and($failed->detail)->toBe('http_500');
});

it('auto-sends once per call in business hours under the daily cap', function () {
    $module = tamas2Module();
    $module->saveMessagingPolicy('فروشگاه نمونه', '', true, 'sms', 1);
    $first = $module->ingest(['caller_number' => '09123456789'], 'manual')['call'];

    $counts = $module->autoSendDue();
    expect($counts)->toBe(['mock' => 1, 'sent' => 0, 'failed' => 0, 'skipped' => 0]);

    // Second sweep: already auto-sent, nothing more goes out.
    expect($module->autoSendDue()['mock'])->toBe(0)
        ->and(DB::table('tamasyar_messages')->count())->toBe(1);

    // A new call from the same number hits the daily cap of 1.
    $module->setStatus((int) $first->id, 'closed');
    $second = $module->ingest(['caller_number' => '09123456789'], 'manual')['call'];
    $capped = $module->sendMessage((int) $second->id, auto: true);
    expect($capped->status)->toBe('skipped')->and($capped->detail)->toBe('daily_cap');

    // Outside business hours an automatic send is skipped and logged.
    Carbon::setTestNow(Carbon::parse('2027-01-04 23:30:00'));
    $third = $module->ingest(['caller_number' => '09120001111'], 'manual')['call'];
    $night = $module->sendMessage((int) $third->id, auto: true);
    expect($night->status)->toBe('skipped')->and($night->detail)->toBe('outside_business_hours');

    // Auto-send off: the sweep does nothing at all.
    $module->saveMessagingPolicy('فروشگاه نمونه', '', false, 'sms', 2);
    expect($module->autoSendDue())->toBe(['mock' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0]);
});

it('auto-sends right after a signed webhook call when enabled', function () {
    $module = tamas2Module();
    $module->saveSecret('tamas-secret-123456');
    $module->saveMessagingPolicy('فروشگاه نمونه', '', true, 'sms', 2);

    $body = json_encode(['uniqueid' => 'cdr-auto-1', 'src' => '09123456789', 'disposition' => 'NO ANSWER']);
    $timestamp = (string) now()->timestamp;
    $this->call('POST', '/hooks/calls/1', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_TAMAS_TIMESTAMP' => $timestamp,
        'HTTP_X_TAMAS_SIGNATURE' => TamasYar::signature('tamas-secret-123456', $timestamp, $body),
    ], $body)->assertCreated();

    $message = DB::table('tamasyar_messages')->first();
    expect($message->status)->toBe('mock')->and((int) $message->auto)->toBe(1);
});

it('stops sending after a reply or recovery', function () {
    $module = tamas2Module();
    $call = $module->ingest(['caller_number' => '09123456789'], 'manual')['call'];
    $module->markReplied((int) $call->id);
    $stopped = $module->sendMessage((int) $call->id);
    expect($stopped->status)->toBe('skipped')->and($stopped->detail)->toBe('stopped')
        ->and($module->call((int) $call->id)->replied_at)->not->toBeNull();

    $other = $module->ingest(['caller_number' => '09120002222'], 'manual')['call'];
    $module->setStatus((int) $other->id, 'recovered');
    expect($module->sendMessage((int) $other->id)->detail)->toBe('stopped');
});

it('schedules callbacks and surfaces due reminders in the panel', function () {
    $module = tamas2Module();
    $admin = User::factory()->create(['shop_id' => 1, 'role' => 'admin']);
    $call = $module->ingest(['caller_number' => '09123456789', 'caller_name' => 'سارا'], 'manual')['call'];

    $scheduled = $module->scheduleCallback((int) $call->id, Carbon::parse('2027-01-04 09:30:00'), $admin->id);
    expect($scheduled->callback_at)->toBe('2027-01-04 09:30:00')
        ->and($scheduled->due_at)->toBe('2027-01-04 09:30:00')
        ->and($scheduled->status)->toBe('in_progress')
        ->and($module->dueCallbacks())->toHaveCount(1);

    $this->actingAs($admin)->get('/workspace?tab=tamas')->assertOk()
        ->assertSee('یادآوری تماس برگشتی')->assertSee('09123456789');
    $this->get('/tamasyar/missed-calls')->assertOk()->assertSee('یادآوری تماس برگشتی');

    // Resolving the call clears it from the reminders.
    $module->setStatus((int) $call->id, 'recovered');
    expect($module->dueCallbacks())->toBeEmpty();
});

it('converts a recovered call to an order with a two-way link, idempotently', function () {
    $module = tamas2Module();
    $call = $module->ingest(['caller_number' => '09123456789', 'caller_name' => 'سارا'], 'manual')['call'];
    $module->setStatus((int) $call->id, 'recovered');

    $converted = $module->convertToOrder((int) $call->id, ['title' => 'کیف چرمی', 'amount' => 850000, 'qty' => 1]);
    expect($converted->status)->toBe('converted')
        ->and($converted->order_id)->not->toBeNull()
        ->and($converted->resolved_at)->not->toBeNull();

    $order = DB::table('orders')->find($converted->order_id);
    expect($order->channel_kind)->toBe('phone')
        ->and($order->external_id)->toBe('tamasyar-call-'.$call->id)
        ->and($order->source_text)->toContain('tamasyar_call:'.$call->id)
        ->and($order->title)->toBe('کیف چرمی')
        ->and(DB::table('customers')->where('mobile', '09123456789')->exists())->toBeTrue();

    // Converting again returns the same order; no duplicate is created.
    $again = $module->convertToOrder((int) $call->id, ['title' => 'کیف چرمی', 'amount' => 850000, 'qty' => 1]);
    expect($again->order_id)->toBe($converted->order_id)
        ->and(DB::table('orders')->count())->toBe(1);

    // And sending stops for a converted call.
    expect($module->sendMessage((int) $call->id)->detail)->toBe('stopped');
});

it('runs the phase 2 panel actions end to end', function () {
    $module = tamas2Module();
    $admin = User::factory()->create(['shop_id' => 1, 'role' => 'admin']);
    $this->actingAs($admin);
    $call = $module->ingest(['caller_number' => '09123456789'], 'manual')['call'];

    $this->post('/workspace/tamas/messaging', [
        'business_name' => 'فروشگاه نمونه', 'link' => 'https://example.test',
        'auto_send' => '1', 'auto_channel' => 'sms', 'daily_cap' => 3,
    ])->assertRedirect()->assertSessionHas('success');
    expect($module->autoSendEnabled())->toBeTrue()->and($module->dailyCap())->toBe(3);

    $this->post("/workspace/tamas/calls/{$call->id}/send", [])
        ->assertRedirect()->assertSessionHas('success');
    expect(DB::table('tamasyar_messages')->where('status', 'mock')->count())->toBe(1);

    $this->post("/workspace/tamas/calls/{$call->id}/callback", ['callback_at' => '2027-01-04T12:00'])
        ->assertRedirect()->assertSessionHas('success');
    expect($module->call((int) $call->id)->callback_at)->toBe('2027-01-04 12:00:00');

    $this->post("/workspace/tamas/calls/{$call->id}/convert", ['amount' => 500000, 'qty' => 1])
        ->assertRedirect()->assertSessionHas('success');
    expect($module->call((int) $call->id)->status)->toBe('converted');

    $this->get('/workspace?tab=tamas&call_status=converted')->assertOk()
        ->assertSee('پیام خودکار و کانال‌های ارسال')->assertSee('لاگ ارسال پیام');

    // Finance still cannot work the queue or the messaging settings.
    $this->actingAs(User::factory()->create(['shop_id' => 1, 'role' => 'finance']));
    $this->post("/workspace/tamas/calls/{$call->id}/send", [])->assertForbidden();
    $this->post('/workspace/tamas/messaging', ['auto_channel' => 'sms', 'daily_cap' => 1])->assertForbidden();
});

it('keeps the previous order path and module-off behaviour untouched', function () {
    // Module off (default): no auto-send, manual send is a logged skip.
    $module = new TamasYar(1);
    $module->saveTemplate('پیگیری', 'sms', 'سلام از {shop}');
    $call = $module->ingest(['caller_number' => '09123456789'], 'manual')['call'];
    expect($module->enabled())->toBeFalse()
        ->and($module->autoSendEnabled())->toBeFalse()
        ->and($module->autoSendDue())->toBe(['mock' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0])
        ->and($module->sendMessage((int) $call->id)->detail)->toBe('module_off');

    // The old order path still works exactly as before.
    $store = new Store(1);
    $store->apply('product', ['name' => 'Bag', 'sku' => 'B1', 'price' => 800, 'stock' => 1]);
    $orderId = $store->apply('order', [
        'title' => 'Bag', 'amount' => 800, 'channel_kind' => 'phone',
        'mobile' => '09123456789', 'qty' => 1, 'external_id' => 'old-path-p2',
    ]);
    expect($store->rows('orders')->find($orderId)->stage)->toBe('new')
        ->and(DB::table('orders')->where('external_id', 'like', 'tamasyar%')->count())->toBe(0);
});
