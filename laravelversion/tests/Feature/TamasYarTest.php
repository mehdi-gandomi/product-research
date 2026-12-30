<?php

use App\Models\User;
use App\Modules\TamasYar\TamasYar;
use App\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Monday 2027-01-04, inside the default 09:00-21:00 business hours.
    Carbon::setTestNow(Carbon::parse('2027-01-04 10:00:00'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function tamasModule(bool $enable = true, int $shop = 1): TamasYar
{
    $module = new TamasYar($shop);
    if ($enable) {
        $module->setEnabled(true);
    }

    return $module;
}

function tamasPost($test, array $payload, string $secret, int $shop = 1, ?int $timestamp = null)
{
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
    $timestamp = (string) ($timestamp ?? now()->timestamp);

    return $test->call('POST', "/hooks/calls/$shop", [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_TAMAS_TIMESTAMP' => $timestamp,
        'HTTP_X_TAMAS_SIGNATURE' => TamasYar::signature($secret, $timestamp, $body),
    ], $body);
}

it('keeps the previous behaviour while Tamas Yar is off', function () {
    $module = tamasModule(enable: false);
    $module->saveSecret('tamas-secret-123456');
    expect($module->enabled())->toBeFalse();

    // The webhook is rejected and stores nothing.
    tamasPost($this, ['caller_number' => '09123456789', 'external_id' => 'cdr-1'], 'tamas-secret-123456')
        ->assertForbidden();
    expect(DB::table('tamasyar_calls')->count())->toBe(0);

    // The old order path is untouched.
    $store = new Store(1);
    $store->apply('product', ['name' => 'Bag', 'sku' => 'B1', 'price' => 800, 'stock' => 1]);
    $orderId = $store->apply('order', [
        'title' => 'Bag', 'amount' => 800, 'channel_kind' => 'phone',
        'mobile' => '09123456789', 'qty' => 1, 'external_id' => 'old-path-1',
    ]);
    expect($store->rows('orders')->find($orderId)->stage)->toBe('new');
});

it('accepts a signed Issabel CDR webhook and is idempotent by external id', function () {
    $module = tamasModule();
    $module->saveSecret('tamas-secret-123456');

    $payload = [
        'uniqueid' => '1700000000.42', 'src' => '"Sara" <+989123456789>',
        'dst' => '100', 'disposition' => 'NO ANSWER',
        'calldate' => '2027-01-04 09:45:00', 'duration' => 25, 'billsec' => 0,
    ];
    tamasPost($this, $payload, 'tamas-secret-123456')
        ->assertCreated()
        ->assertJsonPath('status', 'new')
        ->assertJsonPath('duplicate', false)
        ->assertJsonPath('repeat_count', 1);

    $call = DB::table('tamasyar_calls')->first();
    expect($call->caller_number)->toBe('09123456789')
        ->and($call->caller_name)->toBe('Sara')
        ->and($call->source)->toBe('webhook')
        ->and($call->next_action)->not->toBeEmpty()
        // In business hours: due and SLA are call time + 30 minutes.
        ->and($call->due_at)->toBe('2027-01-04 10:15:00')
        ->and($call->sla_due_at)->toBe('2027-01-04 10:15:00');

    // Same delivery again: same row, no repeat increment.
    tamasPost($this, $payload, 'tamas-secret-123456')
        ->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('repeat_count', 1);
    expect(DB::table('tamasyar_calls')->count())->toBe(1);

    // Answered calls are acknowledged and ignored.
    tamasPost($this, ['uniqueid' => 'x2', 'src' => '09120000000', 'disposition' => 'ANSWERED'], 'tamas-secret-123456')
        ->assertOk()->assertJsonPath('ignored', true);
    expect(DB::table('tamasyar_calls')->count())->toBe(1);

    // Bad signature and stale timestamp are rejected.
    tamasPost($this, $payload, 'wrong-secret-123456')->assertUnauthorized();
    tamasPost($this, $payload, 'tamas-secret-123456', timestamp: now()->timestamp - 3600)->assertUnauthorized();
});

it('merges repeats inside the dedupe window and opens a new row after it', function () {
    $module = tamasModule();
    $first = $module->ingest(['caller_number' => '۰۹۱۲۳۴۵۶۷۸۹', 'called_at' => '2027-01-04 09:00:00'], 'manual');
    $second = $module->ingest(['caller_number' => '+98 912 345 6789', 'called_at' => '2027-01-04 10:00:00'], 'manual');

    expect($first['merged'])->toBeFalse()
        ->and($second['merged'])->toBeTrue()
        ->and($second['call']->id)->toBe($first['call']->id)
        ->and($second['call']->repeat_count)->toBe(2)
        ->and($second['call']->priority)->toBeGreaterThan($first['call']->priority);

    // Outside the 24h window it is a fresh follow-up.
    $third = $module->ingest(['caller_number' => '09123456789', 'called_at' => '2027-01-06 10:00:00'], 'manual');
    expect($third['merged'])->toBeFalse()
        ->and(DB::table('tamasyar_calls')->count())->toBe(2);

    // A closed row never absorbs a new call.
    $module->setStatus((int) $third['call']->id, 'closed');
    $fourth = $module->ingest(['caller_number' => '09123456789', 'called_at' => '2027-01-06 11:00:00'], 'manual');
    expect($fourth['merged'])->toBeFalse();
});

it('puts the due time at the next opening outside business hours', function () {
    $module = tamasModule();
    // Friday 2027-01-01 22:30: Friday is off and it is after hours,
    // so the next opening is Saturday 09:00, SLA 30 minutes later.
    [$due, $sla] = $module->dueTimes(Carbon::parse('2027-01-01 22:30:00'));
    expect($due->format('Y-m-d H:i'))->toBe('2027-01-02 09:00')
        ->and($sla->format('Y-m-d H:i'))->toBe('2027-01-02 09:30');

    // Before opening on a business day: due at opening the same day.
    [$due] = $module->dueTimes(Carbon::parse('2027-01-04 07:15:00'));
    expect($due->format('Y-m-d H:i'))->toBe('2027-01-04 09:00');

    $result = $module->ingest(['caller_number' => '09120001111', 'called_at' => '2027-01-01 22:30:00'], 'webhook');
    expect($result['call']->due_at)->toBe('2027-01-02 09:00:00');
});

it('orders the queue by priority then due time and flags overdue rows', function () {
    $module = tamasModule();
    $store = new Store(1);
    // A known customer with an order outranks a stranger.
    $store->apply('product', ['name' => 'Bag', 'sku' => 'B1', 'price' => 800, 'stock' => 5]);
    $store->apply('order', [
        'title' => 'Bag', 'amount' => 800, 'channel_kind' => 'phone',
        'mobile' => '09121111111', 'name' => 'Sara', 'qty' => 1, 'external_id' => 'q-1',
    ]);
    $module->ingest(['caller_number' => '09122222222', 'called_at' => '2027-01-04 09:50:00'], 'manual');
    $known = $module->ingest(['caller_number' => '09121111111', 'called_at' => '2027-01-04 09:55:00'], 'manual');
    $overdue = $module->ingest(['caller_number' => '09123333333', 'called_at' => '2027-01-04 08:00:00'], 'manual');

    $queue = $module->queue();
    expect($queue->first()->id)->toBe($known['call']->id)
        ->and($known['call']->customer_id)->not->toBeNull()
        ->and($queue->firstWhere('id', $overdue['call']->id)->is_overdue)->toBeTrue()
        ->and($queue->firstWhere('id', $overdue['call']->id)->sla_breached)->toBeTrue();
});

it('assigns, records attempts and walks the statuses', function () {
    $module = tamasModule();
    $operator = User::factory()->create(['shop_id' => 1, 'role' => 'sales']);
    $call = $module->ingest(['caller_number' => '09123456789'], 'manual')['call'];

    $assigned = $module->assign((int) $call->id, $operator->id, $operator->id);
    expect($assigned->assignee_user_id)->toBe($operator->id)
        ->and($assigned->status)->toBe('in_progress');

    $called = $module->logAttempt((int) $call->id, 'call', 'no_answer', 'زنگ خورد، جواب نداد', $operator->id);
    expect($called->status)->toBe('called')
        ->and($called->first_response_at)->not->toBeNull();

    $recovered = $module->setStatus((int) $call->id, 'recovered', $operator->id);
    expect($recovered->resolved_at)->not->toBeNull()
        ->and($module->attempts((int) $call->id)->count())->toBe(3)
        ->and($module->queue())->toBeEmpty()
        ->and($module->queue('recovered'))->toHaveCount(1);
});

it('imports CSV with header aliases, skipping answered and invalid rows', function () {
    $module = tamasModule();
    $csv = "uniqueid,src,calldate,disposition\n"
        ."a1,09123456789,2027-01-04 09:10:00,NO ANSWER\n"
        ."a2,09120000000,2027-01-04 09:20:00,ANSWERED\n"
        ."a3,not-a-number,2027-01-04 09:30:00,NO ANSWER\n"
        ."a1,09123456789,2027-01-04 09:10:00,NO ANSWER\n"
        .",09123456789,2027-01-04 09:40:00,NO ANSWER\n";

    $counts = $module->importCsv($csv);
    expect($counts)->toBe(['imported' => 1, 'merged' => 1, 'duplicates' => 1, 'skipped' => 2])
        ->and(DB::table('tamasyar_calls')->first()->repeat_count)->toBe(2);

    // Headerless Persian list works too.
    $counts = $module->importCsv("09125555555,رضا\n");
    expect($counts['imported'])->toBe(1);
});

it('runs manual entry, simulator, templates and the panel tab', function () {
    $module = tamasModule();
    $admin = User::factory()->create(['shop_id' => 1, 'role' => 'admin']);
    $this->actingAs($admin);

    $this->post('/workspace/tamas/calls', ['caller_number' => '09123456789', 'caller_name' => 'سارا'])
        ->assertRedirect()->assertSessionHas('success');
    $this->post('/workspace/tamas/simulate', ['caller_number' => '09120009999', 'minutes_ago' => 5])
        ->assertRedirect()->assertSessionHas('success');
    $this->post('/workspace/tamas/templates', [
        'name' => 'پیگیری اول', 'channel' => 'sms',
        'body' => 'سلام، از {shop} تماس گرفتیم و پاسخگو نبودیم؛ در خدمتیم.',
    ])->assertRedirect()->assertSessionHas('success');

    expect(DB::table('tamasyar_calls')->where('source', 'manual')->count())->toBe(1)
        ->and(DB::table('tamasyar_calls')->where('source', 'simulator')->count())->toBe(1)
        ->and($module->templates())->toHaveCount(1);

    $this->get('/workspace?tab=tamas')->assertOk()
        ->assertSee('تماس‌یار')->assertSee('09123456789')->assertSee('صف پیگیری تماس‌ها');

    // The module's own Filament panel renders the same queue.
    $this->get('/tamasyar/missed-calls')->assertOk()->assertSee('09123456789');

    // Finance cannot work the call queue.
    $this->actingAs(User::factory()->create(['shop_id' => 1, 'role' => 'finance']));
    $this->post('/workspace/tamas/simulate', [])->assertForbidden();
});

it('keeps fa and en module lang keys in parity', function () {
    $flatten = function (array $items, string $prefix = '') use (&$flatten): array {
        $keys = [];
        foreach ($items as $key => $value) {
            $keys = array_merge($keys, is_array($value)
                ? $flatten($value, $prefix.$key.'.') : [$prefix.$key]);
        }

        return $keys;
    };
    $fa = $flatten(require app_path('Modules/TamasYar/lang/fa/tamasyar.php'));
    $en = $flatten(require app_path('Modules/TamasYar/lang/en/tamasyar.php'));
    sort($fa);
    sort($en);
    expect($fa)->toBe($en);
});

it('is extractable: own tables, settings and no host table writes', function () {
    $module = tamasModule();
    $module->saveSecret('tamas-secret-123456');
    $module->ingest(['caller_number' => '09129999999'], 'simulator');

    // Settings live in the module table, encrypted, not the host table.
    $row = DB::table('tamasyar_settings')->where('key', 'tamasyar.webhook')->first();
    expect($row)->not->toBeNull()
        ->and($row->value)->not->toContain('tamas-secret-123456')
        ->and(DB::table('settings')->where('key', 'like', '%tamas%')->count())->toBe(0)
        // Unknown caller: no host customer was created as a side effect.
        ->and(DB::table('customers')->where('mobile', '09129999999')->exists())->toBeFalse();
});
