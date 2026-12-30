<?php

use App\Models\User;
use App\Modules\TamasYar\TamasYar;
use Database\Seeders\TamasYarSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Monday 2027-01-04 10:00, inside default business hours.
    Carbon::setTestNow(Carbon::parse('2027-01-04 10:00:00'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function tamas3Module(): TamasYar
{
    $module = new TamasYar(1);
    $module->setEnabled(true);

    return $module;
}

it('reports missed, recovered, converted, rates, response time and SLA overdue', function () {
    $module = tamas3Module();

    // Two recovered (one of them converted), one open past SLA, one fresh.
    $recovered = $module->ingest(['caller_number' => '09120000001', 'called_at' => now()->subHours(3)], 'webhook')['call'];
    DB::table('tamasyar_calls')->where('id', $recovered->id)
        ->update(['first_response_at' => now()->subHours(3)->addMinutes(30)]);
    $module->setStatus((int) $recovered->id, 'recovered');

    $converted = $module->ingest(['caller_number' => '09120000002', 'called_at' => now()->subHours(2)], 'csv')['call'];
    DB::table('tamasyar_calls')->where('id', $converted->id)
        ->update(['first_response_at' => now()->subHours(2)->addMinutes(10)]);
    $module->convertToOrder((int) $converted->id, ['title' => 'سفارش تلفنی', 'amount' => 500000, 'qty' => 1]);

    $stale = $module->ingest(['caller_number' => '09120000003', 'called_at' => now()->subHours(5)], 'manual')['call'];
    $module->ingest(['caller_number' => '09120000004', 'called_at' => now()], 'simulator');

    $report = $module->report();
    expect($report['missed'])->toBe(4)
        ->and($report['recovered'])->toBe(2)
        ->and($report['converted'])->toBe(1)
        ->and($report['open'])->toBe(2)
        ->and($report['recovery_rate'])->toBe(50)
        ->and($report['conversion_rate'])->toBe(25)
        ->and($report['avg_response_minutes'])->toBe(20)
        ->and($report['responded'])->toBe(2)
        ->and($report['sla_overdue'])->toBe(1)
        ->and($report['due_overdue'])->toBe(1)
        ->and($report['by_status']['recovered'])->toBe(1)
        ->and($report['by_status']['converted'])->toBe(1)
        ->and($report['by_source'])->toBe(['webhook' => 1, 'csv' => 1, 'manual' => 1, 'simulator' => 1]);

    // Period filter is by called_at: only the fresh call is from now on.
    $recent = $module->report(now()->subMinutes(30));
    expect($recent['missed'])->toBe(1)
        ->and($recent['recovery_rate'])->toBe(0)
        ->and($recent['avg_response_minutes'])->toBeNull()
        // SLA-overdue is always "right now", independent of the period.
        ->and($recent['sla_overdue'])->toBe(1);

    // Another shop's calls never leak into the report.
    $other = new TamasYar(2);
    $other->setEnabled(true);
    $other->ingest(['caller_number' => '09120000009'], 'manual');
    expect($module->report()['missed'])->toBe(4);
});

it('filters the queue by status, assignee, source, search and overdue', function () {
    $module = tamas3Module();
    $admin = User::factory()->create(['shop_id' => 1, 'role' => 'admin']);
    $sales = User::factory()->create(['shop_id' => 1, 'role' => 'sales']);

    $a = $module->ingest(['caller_number' => '09121111111', 'caller_name' => 'سارا محمدی'], 'webhook')['call'];
    $b = $module->ingest(['caller_number' => '09122222222', 'caller_name' => 'رضا'], 'csv')['call'];
    $c = $module->ingest(['caller_number' => '09123333333', 'called_at' => now()->subHours(4)], 'manual')['call'];
    $module->assign((int) $a->id, $sales->id, $admin->id);
    $module->setStatus((int) $b->id, 'closed');

    expect($module->queue())->toHaveCount(2) // open only by default
        ->and($module->queue('all'))->toHaveCount(3)
        ->and($module->queue('closed')->pluck('id')->all())->toBe([(int) $b->id])
        ->and($module->queue(null, $sales->id)->pluck('id')->all())->toBe([(int) $a->id])
        ->and($module->queue(null, 0)->pluck('id')->all())->toBe([(int) $c->id])
        ->and($module->queue(null, null, 'webhook')->pluck('id')->all())->toBe([(int) $a->id])
        ->and($module->queue('all', null, null, 'سارا')->pluck('id')->all())->toBe([(int) $a->id])
        ->and($module->queue('all', null, null, '0912333')->pluck('id')->all())->toBe([(int) $c->id])
        ->and($module->queue(null, null, null, null, true)->pluck('id')->all())->toBe([(int) $c->id])
        ->and($module->queue('all', null, null, 'ناموجود'))->toHaveCount(0);
});

it('seeds labeled sample data idempotently with mock sending off', function () {
    (new TamasYarSeeder)->run();
    (new TamasYarSeeder)->run();

    $shopId = (int) DB::table('shops')->where('name', 'فروشگاه نمونه تماس‌یار')->value('id');
    expect($shopId)->toBeGreaterThan(0)
        ->and(DB::table('shops')->where('name', 'فروشگاه نمونه تماس‌یار')->count())->toBe(1);

    $module = new TamasYar($shopId);
    expect($module->enabled())->toBeTrue()
        ->and($module->autoSendEnabled())->toBeFalse()
        ->and($module->templates())->toHaveCount(2)
        ->and($module->channelConfigured('sms'))->toBeFalse();

    $calls = DB::table('tamasyar_calls')->where('shop_id', $shopId)->get();
    expect($calls)->toHaveCount(5)
        ->and($calls->every(fn ($call) => str_starts_with((string) $call->external_id, 'sample-')))->toBeTrue()
        ->and($calls->pluck('status')->sort()->values()->all())
        ->toBe(['closed', 'converted', 'in_progress', 'new', 'recovered']);

    // The converted sample really created one sample order, linked both ways.
    $converted = $calls->firstWhere('status', 'converted');
    expect($converted->order_id)->not->toBeNull()
        ->and(DB::table('orders')->where('id', $converted->order_id)->count())->toBe(1)
        ->and(DB::table('orders')->count())->toBe(1);

    $report = $module->report();
    expect($report['missed'])->toBe(5)
        ->and($report['recovered'])->toBe(2)
        ->and($report['converted'])->toBe(1)
        ->and($report['recovery_rate'])->toBe(40);

    // Sample rows are flagged for the panel badge.
    expect($module->queue('all')->every(fn ($call) => $call->is_sample))->toBeTrue();
});

it('renders the unified panel tab with report, filters and actions', function () {
    $module = tamas3Module();
    $admin = User::factory()->create(['shop_id' => 1, 'role' => 'admin']);
    $module->ingest(['caller_number' => '09123456789', 'caller_name' => 'سارا'], 'manual');
    $module->saveTemplate('پیگیری اول', 'sms', 'سلام {name}، از {shop} تماس گرفتیم.');

    $this->actingAs($admin);
    $this->get('/workspace?tab=tamas')->assertOk()
        ->assertSee('گزارش تماس‌یار')
        ->assertSee('نرخ بازیابی')
        ->assertSee('عقب‌افتاده از SLA (همین حالا)')
        ->assertSee('فیلتر وضعیت')
        ->assertSee('فقط عقب‌افتاده‌ها')
        ->assertSee('09123456789')
        ->assertSee('شبیه‌ساز تماس')
        ->assertSee('ورود از فایل CSV')
        ->assertSee('قانون ضدتکرار، SLA و ساعت کاری');

    // Filtered views through the same tab.
    $this->get('/workspace?tab=tamas&call_q=0912345')->assertOk()->assertSee('09123456789');
    $this->get('/workspace?tab=tamas&call_q=ناموجود')->assertOk()->assertDontSee('09123456789');
    $this->get('/workspace?tab=tamas&call_period=month')->assertOk()->assertSee('گزارش تماس‌یار');
    $this->get('/workspace?tab=tamas&call_overdue=1')->assertOk();

    // The standalone Filament panel shows the same report and filters.
    $this->get('/tamasyar/missed-calls')->assertOk()
        ->assertSee('09123456789')
        ->assertSee('گزارش تماس‌یار');

    // Module off: report and queue stay hidden, previous behaviour intact.
    $module->setEnabled(false);
    $this->get('/workspace?tab=tamas')->assertOk()
        ->assertSee('ماژول خاموش است')
        ->assertDontSee('گزارش تماس‌یار');
});
