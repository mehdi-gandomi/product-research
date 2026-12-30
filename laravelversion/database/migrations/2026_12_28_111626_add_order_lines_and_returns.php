<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedBigInteger('discount')->default(0);
            $table->string('return_reason', 400)->nullable();
        });
        Schema::create('order_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('variant_id')->nullable();
            $table->string('label');
            $table->unsignedBigInteger('unit_price');
            $table->unsignedInteger('qty');
            $table->index(['shop_id', 'order_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_lines');
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn(['discount', 'return_reason']));
    }
};
