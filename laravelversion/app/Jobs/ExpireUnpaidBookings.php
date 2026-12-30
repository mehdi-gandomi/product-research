<?php

namespace App\Jobs;

use App\NobatYar;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Release Nobat Yar slots whose deposit deadline passed unpaid, and tell
 * the customer. Scheduled every minute; also runnable by hand from the
 * console command nobatyar:expire.
 */
class ExpireUnpaidBookings implements ShouldQueue
{
    use Queueable;

    public function handle(): int
    {
        return NobatYar::expireAllUnpaid();
    }
}
