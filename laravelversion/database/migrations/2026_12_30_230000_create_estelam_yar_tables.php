<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Estelam Yar (استعلام‌یار) module: supplier price lists, price history and
 * price inquiries. The module toggle lives in settings (module.estelamyar)
 * and is absent = off, so existing shops keep their previous behaviour.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('price_lists')) {
            Schema::create('price_lists', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('shop_id');
                $table->string('supplier_name', 120);
                $table->string('title', 160);
                $table->boolean('active')->default(true);
                $table->timestamps();
                $table->index(['shop_id', 'active']);
            });
        }
        if (! Schema::hasTable('price_items')) {
            Schema::create('price_items', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('shop_id');
                $table->unsignedBigInteger('price_list_id');
                $table->unsignedBigInteger('product_id')->nullable();
                $table->string('code', 80);
                $table->string('code_normalized', 80);
                $table->string('name', 200);
                $table->string('name_normalized', 200);
                $table->unsignedBigInteger('price');
                $table->integer('stock')->nullable();
                $table->string('unit', 40)->nullable();
                $table->boolean('active')->default(true);
                $table->timestamps();
                $table->unique(['price_list_id', 'code_normalized']);
                $table->index(['shop_id', 'code_normalized']);
                $table->index(['shop_id', 'name_normalized']);
            });
        }
        if (! Schema::hasTable('price_history')) {
            Schema::create('price_history', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('shop_id');
                $table->unsignedBigInteger('price_item_id');
                $table->unsignedBigInteger('old_price')->nullable();
                $table->unsignedBigInteger('new_price');
                $table->string('source', 30)->default('manual');
                $table->timestamp('created_at')->nullable();
                $table->index(['shop_id', 'price_item_id', 'id']);
            });
        }
        if (! Schema::hasTable('price_inquiries')) {
            Schema::create('price_inquiries', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('shop_id');
                $table->string('channel_kind', 60);
                $table->unsignedBigInteger('conversation_id')->nullable();
                $table->string('query_text', 500);
                $table->string('normalized', 500);
                $table->string('status', 30)->default('unanswered');
                $table->unsignedBigInteger('price_item_id')->nullable();
                $table->unsignedBigInteger('order_id')->nullable();
                $table->unsignedInteger('result_count')->default(0);
                $table->text('reply_text')->nullable();
                $table->string('external_key', 160)->nullable();
                $table->timestamps();
                $table->index(['shop_id', 'status', 'id']);
            });
            DB::statement('CREATE UNIQUE INDEX price_inquiries_external ON price_inquiries(shop_id, external_key) WHERE external_key IS NOT NULL');
        }
        if (Schema::hasTable('order_lines') && ! Schema::hasColumn('order_lines', 'price_item_id')) {
            Schema::table('order_lines', function (Blueprint $table) {
                $table->unsignedBigInteger('price_item_id')->nullable();
                $table->unsignedBigInteger('price_list_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('order_lines') && Schema::hasColumn('order_lines', 'price_item_id')) {
            Schema::table('order_lines', fn (Blueprint $table) => $table->dropColumn(['price_item_id', 'price_list_id']));
        }
        foreach (['price_inquiries', 'price_history', 'price_items', 'price_lists'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
