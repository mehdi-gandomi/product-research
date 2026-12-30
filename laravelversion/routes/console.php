<?php

use App\Jobs\ExpireUnpaidBookings;
use App\Jobs\SendBookingReminders;
use App\Jobs\SendFollowUpReminders;
use App\Models\User;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::job(new SendFollowUpReminders)->dailyAt('08:00');
Schedule::job(new ExpireUnpaidBookings)->everyMinute();
Schedule::job(new SendBookingReminders)->hourly();

Artisan::command('nobatyar:expire', function () {
    $released = (new ExpireUnpaidBookings)->handle();
    $this->info("Unpaid bookings released: $released");
})->purpose('Release Nobat Yar slots whose deposit deadline passed');

Artisan::command('nobatyar:reminders', function () {
    $sent = (new SendBookingReminders)->handle();
    $this->info("Booking reminders sent: $sent");
})->purpose('Send Nobat Yar appointment reminders (once per booking per day)');

Artisan::command('shop:follow-ups', function () {
    $sent = (new SendFollowUpReminders)->handle();
    $this->info("Follow-up reminders sent: $sent");
})->purpose('Send panel reminders for overdue order follow-ups');

Schedule::call(function () {
    DB::table('reservations')->where('status', 'active')->whereRaw('datetime(expires_at)<=CURRENT_TIMESTAMP')->update(['status' => 'expired']);
})->everyMinute();

Artisan::command('shop:backup', function () {
    $path = storage_path('app/private/shop-'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(3)).'.sqlite');
    File::ensureDirectoryExists(dirname($path));
    DB::statement('VACUUM INTO ?', [$path]);
    $check = new PDO('sqlite:'.$path);
    if ($check->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') {
        throw new RuntimeException('Invalid backup');
    }
    $this->info($path);
});

Artisan::command('shop:import {file} {--dry-run}', function () {
    $path = realpath($this->argument('file'));
    if (! $path || ! is_file($path)) {
        throw new RuntimeException('Missing source');
    }
    $source = new PDO('sqlite:'.$path);
    $source->exec('PRAGMA query_only=ON');
    $source->beginTransaction();
    $tables = ['users', 'channels', 'customers', 'conversations', 'products', 'product_variants', 'orders', 'order_versions', 'payments', 'reservations', 'capacity_slots', 'reply_templates', 'settings', 'events', 'outbox', 'idempotency_keys', 'ig_rules', 'ig_flows', 'ig_events', 'ig_message_log'];
    DB::beginTransaction();
    try {
        if (DB::table('shops')->count() !== 1 || $source->query('SELECT COUNT(*) FROM shops')->fetchColumn() != 1) {
            throw new RuntimeException('Single shop required');
        }
        $shop = $source->query('SELECT name,business_type,brand_color,theme FROM shops WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        if (! $shop) {
            throw new RuntimeException('Expected shop 1');
        }
        DB::table('shops')->where('id', 1)->update($shop);
        foreach ($tables as $table) {
            $target = $table === 'users' ? 'shop_agents' : $table;
            if (DB::table($target)->exists()) {
                throw new RuntimeException("Destination $target must be empty");
            }
            $columns = array_flip(Schema::getColumnListing($target));
            $count = 0;
            foreach ($source->query("SELECT * FROM $table", PDO::FETCH_ASSOC) as $row) {
                if ($row['shop_id'] != 1 || array_diff_key($row, $columns)) {
                    throw new RuntimeException("Unexpected data in $table");
                }
                DB::table($target)->insert($row);
                $count++;
            }
            if (DB::table($target)->count() !== $count) {
                throw new RuntimeException("Count mismatch in $table");
            }
            $this->line("$table $count");
        }
        foreach (['orders', 'payments'] as $table) {
            $sum = $source->query("SELECT COALESCE(SUM(amount),0) FROM $table")->fetchColumn();
            if (DB::table($table)->sum('amount') != $sum) {
                throw new RuntimeException("Amount mismatch in $table");
            }
            $this->line("$table total $sum");
        }
        if ($this->option('dry-run')) {
            DB::rollBack();
        } else {
            DB::commit();
        }
    } catch (Throwable $error) {
        DB::rollBack();
        throw $error;
    } finally {
        $source->rollBack();
    }
});

Artisan::command('shop:owner {email}', function () {
    DB::transaction(function () {
        $user = User::where('email', $this->argument('email'))->firstOrFail();
        if ($user->shop_id || DB::table('users')->where('shop_id', 1)->where('role', 'admin')->exists()) {
            throw new RuntimeException('Owner already assigned');
        }
        $user->shop_id = 1;
        $user->role = 'admin';
        $user->save();
    });
});
