<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('notifications')) {
            Schema::create('notifications', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('type');
                $table->morphs('notifiable');
                $table->text('data');
                $table->timestamp('read_at')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('follow_up_reminders')) {
            Schema::create('follow_up_reminders', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('shop_id');
                $table->unsignedBigInteger('order_id');
                $table->unsignedBigInteger('user_id');
                $table->date('reminded_on');
                $table->timestamp('created_at')->nullable();
                $table->unique(['shop_id', 'order_id', 'user_id', 'reminded_on']);
                $table->index(['shop_id', 'reminded_on']);
            });
        }
        // Existing open orders must not stay without a next action.
        $defaults = [
            'new' => 'بررسی سفارش و تأیید با مشتری',
            'review' => 'تأیید نهایی سفارش با مشتری',
            'confirmed' => 'شروع آماده‌سازی سفارش',
            'preparing' => 'تکمیل آماده‌سازی و بسته‌بندی',
            'ready' => 'ارسال سفارش و ثبت کد رهگیری',
            'shipped' => 'پیگیری تحویل سفارش به مشتری',
        ];
        foreach ($defaults as $stage => $nextAction) {
            DB::table('orders')->where('stage', $stage)
                ->where(fn ($query) => $query->whereNull('next_action')->orWhere('next_action', ''))
                ->update(['next_action' => $nextAction]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('follow_up_reminders');
        Schema::dropIfExists('notifications');
    }
};
