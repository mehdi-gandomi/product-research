<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Nobat Yar (نوبت‌یار) module: services, providers, weekly shifts, bookings
 * with a deposit, the chat booking sessions and the reminder log. The module
 * toggle lives in settings (module.nobatyar) and is absent = off, so existing
 * shops keep the previous order/webhook behaviour exactly. Cancellation and
 * deposit-deadline rules are per-shop settings, not columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('booking_services')) {
            Schema::create('booking_services', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('shop_id');
                $table->string('name', 150);
                $table->unsignedSmallInteger('duration_min')->default(30);
                $table->unsignedBigInteger('price')->default(0);
                // 0 = no deposit; the booking confirms immediately.
                $table->unsignedBigInteger('deposit_amount')->default(0);
                $table->boolean('active')->default(true);
                $table->timestamps();
                $table->index(['shop_id', 'active']);
            });
        }
        if (! Schema::hasTable('booking_providers')) {
            Schema::create('booking_providers', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('shop_id');
                $table->string('name', 120);
                $table->string('mobile', 20)->nullable();
                // Optional messenger conversation for provider notifications.
                $table->unsignedBigInteger('conversation_id')->nullable();
                $table->boolean('active')->default(true);
                $table->timestamps();
                $table->index(['shop_id', 'active']);
            });
        }
        if (! Schema::hasTable('booking_provider_services')) {
            Schema::create('booking_provider_services', function (Blueprint $table) {
                $table->unsignedBigInteger('shop_id');
                $table->unsignedBigInteger('provider_id');
                $table->unsignedBigInteger('service_id');
                $table->primary(['provider_id', 'service_id']);
                $table->index(['shop_id', 'service_id']);
            });
        }
        if (! Schema::hasTable('booking_shifts')) {
            Schema::create('booking_shifts', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('shop_id');
                $table->unsignedBigInteger('provider_id');
                // Carbon dayOfWeek: 0 = Sunday … 6 = Saturday.
                $table->unsignedTinyInteger('weekday');
                $table->string('starts_at', 5);
                $table->string('ends_at', 5);
                $table->boolean('active')->default(true);
                $table->timestamps();
                $table->index(['shop_id', 'provider_id', 'weekday']);
            });
        }
        if (! Schema::hasTable('bookings')) {
            Schema::create('bookings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('shop_id');
                $table->unsignedBigInteger('service_id');
                $table->unsignedBigInteger('provider_id');
                $table->unsignedBigInteger('customer_id')->nullable();
                $table->unsignedBigInteger('conversation_id')->nullable();
                $table->string('customer_name', 120);
                $table->string('mobile', 20);
                $table->string('channel', 30)->default('website');
                $table->dateTime('starts_at');
                $table->dateTime('ends_at');
                // pending_deposit | confirmed | cancelled | expired |
                // completed | no_show
                $table->string('status', 30)->default('pending_deposit');
                $table->unsignedBigInteger('deposit_amount')->default(0);
                // none | pending | review | paid | refunded | forfeited
                $table->string('deposit_status', 20)->default('pending');
                $table->dateTime('deposit_due_at')->nullable();
                // gateway | card_to_card
                $table->string('payment_method', 20)->nullable();
                $table->string('payment_ref', 190)->nullable();
                $table->string('receipt_hash', 150)->nullable();
                $table->unsignedBigInteger('refund_amount')->default(0);
                $table->string('cancel_reason', 400)->nullable();
                $table->dateTime('cancelled_at')->nullable();
                $table->string('external_key', 190)->nullable();
                $table->timestamps();
                $table->index(['shop_id', 'status', 'starts_at']);
                $table->index(['shop_id', 'provider_id', 'starts_at']);
            });
            // Hard guard against double-booking the same provider slot even
            // when two requests race: only one live booking per start time.
            DB::statement("CREATE UNIQUE INDEX bookings_live_slot ON bookings(shop_id, provider_id, starts_at) WHERE status IN ('pending_deposit', 'confirmed')");
            DB::statement('CREATE UNIQUE INDEX bookings_external ON bookings(shop_id, external_key) WHERE external_key IS NOT NULL');
            DB::statement("CREATE UNIQUE INDEX bookings_receipt ON bookings(shop_id, receipt_hash) WHERE receipt_hash IS NOT NULL AND deposit_status != 'rejected'");
        }
        if (! Schema::hasTable('booking_sessions')) {
            Schema::create('booking_sessions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('shop_id');
                $table->unsignedBigInteger('conversation_id');
                // service | provider | day | slot | mobile
                $table->string('step', 20)->default('service');
                $table->unsignedBigInteger('service_id')->nullable();
                $table->unsignedBigInteger('provider_id')->nullable();
                $table->date('day')->nullable();
                $table->dateTime('starts_at')->nullable();
                $table->timestamps();
                $table->unique(['shop_id', 'conversation_id']);
            });
        }
        if (! Schema::hasTable('booking_reminders')) {
            Schema::create('booking_reminders', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('shop_id');
                $table->unsignedBigInteger('booking_id');
                // reminder | cancelled | changed | expired
                $table->string('kind', 20);
                $table->string('channel', 20);
                $table->date('sent_on');
                $table->timestamp('created_at')->nullable();
                // At most once per booking, kind and day.
                $table->unique(['booking_id', 'kind', 'channel', 'sent_on']);
                $table->index(['shop_id', 'sent_on']);
            });
        }
    }

    public function down(): void
    {
        foreach (['booking_reminders', 'booking_sessions', 'bookings', 'booking_shifts', 'booking_provider_services', 'booking_providers', 'booking_services'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
