<?php

namespace App\Jobs;

use App\Models\Order;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Panel reminder for overdue follow-ups. Runs on the queue (scheduled daily)
 * and notifies each shop member at most once per order per day.
 */
class SendFollowUpReminders implements ShouldQueue
{
    use Queueable;

    public function handle(): int
    {
        $sent = 0;
        $shopIds = DB::table('orders')->whereIn('stage', Order::OPEN_STAGES)
            ->whereNotNull('due_at')->whereDate('due_at', '<', today())
            ->distinct()->pluck('shop_id');
        foreach ($shopIds as $shopId) {
            $members = User::where('shop_id', $shopId)->get();
            if ($members->isEmpty()) {
                continue;
            }
            foreach (Order::overdue((int) $shopId)->get() as $order) {
                $recipients = $order->owner_user_id
                    ? $members->where('id', $order->owner_user_id)
                    : $members;
                if ($recipients->isEmpty()) {
                    $recipients = $members;
                }
                foreach ($recipients as $user) {
                    $inserted = DB::table('follow_up_reminders')->insertOrIgnore([
                        'shop_id' => $shopId,
                        'order_id' => $order->id,
                        'user_id' => $user->id,
                        'reminded_on' => today()->toDateString(),
                        'created_at' => now(),
                    ]);
                    if (! $inserted) {
                        continue;
                    }
                    Notification::make()
                        ->title(__('shop.reminder.title', ['id' => $order->id]))
                        ->body(__('shop.reminder.body', [
                            'title' => $order->title,
                            'next_action' => $order->next_action ?: Order::defaultNextAction($order->stage),
                        ]))
                        ->warning()
                        ->actions([
                            Action::make('view')->label(__('shop.reminder.view'))
                                ->url(url('/workspace?tab=board')),
                        ])
                        ->sendToDatabase($user);
                    $sent++;
                }
            }
        }

        return $sent;
    }
}
