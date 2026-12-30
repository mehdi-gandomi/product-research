<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tamas Yar phase 2: reply stop flag, callback scheduling and the
 * per-send message log (mock, sent, failed and skipped alike). All
 * references stay soft ids inside the module; no host foreign keys.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tamasyar_calls')) {
            Schema::table('tamasyar_calls', function (Blueprint $table) {
                if (! Schema::hasColumn('tamasyar_calls', 'replied_at')) {
                    $table->dateTime('replied_at')->nullable();
                }
                if (! Schema::hasColumn('tamasyar_calls', 'callback_at')) {
                    $table->dateTime('callback_at')->nullable();
                }
            });
        }
        if (! Schema::hasTable('tamasyar_messages')) {
            Schema::create('tamasyar_messages', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('shop_id');
                $table->unsignedBigInteger('missed_call_id');
                $table->unsignedBigInteger('template_id')->nullable();
                // sms | whatsapp | telegram | bale
                $table->string('channel', 20);
                $table->string('number', 20);
                $table->string('body', 1000)->nullable();
                // mock | sent | failed | skipped
                $table->string('status', 20);
                // Skip/failure reason or provider detail; never a key.
                $table->string('detail', 500)->nullable();
                $table->boolean('auto')->default(false);
                $table->unsignedBigInteger('user_id')->nullable();
                $table->timestamps();
                $table->index(['shop_id', 'number', 'created_at']);
                $table->index(['shop_id', 'missed_call_id', 'id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tamasyar_messages');
        if (Schema::hasTable('tamasyar_calls')) {
            $columns = array_values(array_filter(['replied_at', 'callback_at'],
                fn (string $column) => Schema::hasColumn('tamasyar_calls', $column)));
            if ($columns !== []) {
                Schema::table('tamasyar_calls', fn (Blueprint $table) => $table->dropColumn($columns));
            }
        }
    }
};
