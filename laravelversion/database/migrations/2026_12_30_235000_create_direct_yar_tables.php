<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Direct Yar (دایرکت‌یار پوشاک) module: Instagram comment-keyword rules bound
 * to a catalog product, the DM size/color flow sessions and campaign events.
 * The module toggle lives in settings (module.directyar) and is absent = off,
 * so existing shops keep the previous Instagram webhook behaviour exactly.
 * Rules reuse ig_rules with kind='directyar' so the old keyword private-reply
 * path (kind='keyword') is untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ig_rules') && ! Schema::hasColumn('ig_rules', 'product_id')) {
            Schema::table('ig_rules', function (Blueprint $table) {
                $table->unsignedBigInteger('product_id')->nullable();
            });
        }
        if (! Schema::hasTable('direct_sessions')) {
            Schema::create('direct_sessions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('shop_id');
                $table->unsignedBigInteger('conversation_id');
                $table->unsignedBigInteger('rule_id')->nullable();
                $table->unsignedBigInteger('product_id')->nullable();
                $table->unsignedBigInteger('variant_id')->nullable();
                $table->unsignedBigInteger('order_id')->nullable();
                $table->string('media_id', 64)->nullable();
                // await_follow | choose_variant | confirm | done | human | cancelled
                $table->string('step', 30)->default('choose_variant');
                $table->boolean('simulated')->default(false);
                $table->timestamps();
                $table->index(['shop_id', 'conversation_id', 'step']);
            });
        }
        if (! Schema::hasTable('direct_events')) {
            Schema::create('direct_events', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('shop_id');
                $table->unsignedBigInteger('rule_id')->nullable();
                $table->unsignedBigInteger('conversation_id')->nullable();
                $table->unsignedBigInteger('order_id')->nullable();
                $table->string('media_id', 64)->nullable();
                // comment | dm | order | human | follow_gate | unavailable |
                // blocked_window | rate_limited
                $table->string('type', 30);
                $table->string('external_key', 190)->nullable();
                $table->boolean('simulated')->default(false);
                $table->timestamp('created_at')->nullable();
                $table->index(['shop_id', 'type', 'created_at']);
                $table->index(['shop_id', 'rule_id', 'type']);
                $table->index(['shop_id', 'media_id', 'type']);
            });
            DB::statement('CREATE UNIQUE INDEX direct_events_external ON direct_events(shop_id, external_key) WHERE external_key IS NOT NULL');
        }
    }

    public function down(): void
    {
        foreach (['direct_events', 'direct_sessions'] as $table) {
            Schema::dropIfExists($table);
        }
        if (Schema::hasTable('ig_rules') && Schema::hasColumn('ig_rules', 'product_id')) {
            Schema::table('ig_rules', fn (Blueprint $table) => $table->dropColumn('product_id'));
        }
    }
};
