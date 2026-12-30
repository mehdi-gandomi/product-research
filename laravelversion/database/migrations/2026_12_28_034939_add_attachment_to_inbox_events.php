<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inbox_events', function (Blueprint $table) {
            $table->string('attachment')->nullable();
            $table->index(['shop_id', 'conversation_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::table('inbox_events', function (Blueprint $table) {
            $table->dropIndex(['shop_id', 'conversation_id', 'id']);
            $table->dropColumn('attachment');
        });
    }
};
