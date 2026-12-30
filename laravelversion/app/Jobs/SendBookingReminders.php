<?php

namespace App\Jobs;

use App\NobatYar;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Appointment reminders on the shop's configured channel (messenger
 * and/or SMS), at most once per booking per day. Scheduled hourly so a
 * booking made inside the reminder window is still reminded.
 */
class SendBookingReminders implements ShouldQueue
{
    use Queueable;

    public function handle(): int
    {
        return NobatYar::sendAllReminders();
    }
}
