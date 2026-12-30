<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tamas Yar (تماس‌یار) module: missed calls, their follow-up attempts and
 * the message templates phase 2 will send from. The module toggle lives
 * in tamasyar_settings (module.tamasyar) and is absent = off, so existing shops
 * keep the previous order/webhook behaviour exactly. Dedupe window, SLA
 * and business hours are per-shop settings, not columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('tamasyar_settings')) {
            Schema::create('tamasyar_settings', function (Blueprint $table) {
                $table->unsignedBigInteger('shop_id');
                $table->string('key', 100);
                $table->text('value');
                $table->primary(['shop_id', 'key']);
            });
        }
        if (! Schema::hasTable('tamasyar_calls')) {
            Schema::create('tamasyar_calls', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('shop_id');
                // PBX/CDR unique id (or CSV row id); the idempotency key.
                $table->string('external_id', 190)->nullable();
                // webhook | csv | manual | simulator
                $table->string('source', 20)->default('manual');
                $table->string('caller_number', 20);
                $table->string('caller_name', 120)->nullable();
                $table->unsignedBigInteger('customer_id')->nullable();
                $table->dateTime('called_at');
                $table->dateTime('last_called_at');
                $table->unsignedInteger('repeat_count')->default(1);
                // new | in_progress | called | recovered | converted | closed
                $table->string('status', 20)->default('new');
                $table->integer('priority')->default(0);
                $table->string('next_action', 160)->nullable();
                $table->dateTime('due_at')->nullable();
                $table->dateTime('sla_due_at')->nullable();
                $table->unsignedBigInteger('assignee_user_id')->nullable();
                // Filled by the phase-2 conversion to an order.
                $table->unsignedBigInteger('order_id')->nullable();
                $table->string('note', 500)->nullable();
                $table->text('raw')->nullable();
                $table->dateTime('first_response_at')->nullable();
                $table->dateTime('resolved_at')->nullable();
                $table->timestamps();
                $table->index(['shop_id', 'status', 'due_at']);
                $table->index(['shop_id', 'caller_number', 'status']);
            });
            // Hard guard for webhook/CSV idempotency even when two
            // deliveries race: one row per external id per shop.
            DB::statement('CREATE UNIQUE INDEX tamasyar_calls_external ON tamasyar_calls(shop_id, external_id) WHERE external_id IS NOT NULL');
        }
        if (! Schema::hasTable('tamasyar_follow_ups')) {
            Schema::create('tamasyar_follow_ups', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('shop_id');
                $table->unsignedBigInteger('missed_call_id');
                $table->unsignedBigInteger('user_id')->nullable();
                // call | message | note | status | assign
                $table->string('kind', 20);
                $table->string('outcome', 60)->nullable();
                $table->string('body', 1000)->nullable();
                $table->timestamps();
                $table->index(['shop_id', 'missed_call_id', 'id']);
            });
        }
        if (! Schema::hasTable('tamasyar_templates')) {
            Schema::create('tamasyar_templates', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('shop_id');
                $table->string('name', 120);
                // sms | whatsapp | telegram | bale
                $table->string('channel', 20)->default('sms');
                $table->string('body', 1000);
                $table->boolean('active')->default(true);
                $table->timestamps();
                $table->index(['shop_id', 'active']);
            });
        }
    }

    public function down(): void
    {
        foreach (['tamasyar_templates', 'tamasyar_follow_ups', 'tamasyar_calls', 'tamasyar_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
