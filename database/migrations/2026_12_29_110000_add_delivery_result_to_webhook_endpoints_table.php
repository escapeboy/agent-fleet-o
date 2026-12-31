<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('webhook_endpoints', function (Blueprint $table) {
            $table->string('last_delivery_status', 20)->nullable();
            $table->text('last_delivery_error')->nullable();
            $table->timestamp('last_delivery_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('webhook_endpoints', function (Blueprint $table) {
            $table->dropColumn(['last_delivery_status', 'last_delivery_error', 'last_delivery_at']);
        });
    }
};
