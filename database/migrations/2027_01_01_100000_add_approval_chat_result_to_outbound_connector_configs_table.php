<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outbound_connector_configs', function (Blueprint $table) {
            $table->string('approval_chat_last_status', 20)->nullable();
            $table->string('approval_chat_last_error', 100)->nullable();
            $table->timestamp('approval_chat_last_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('outbound_connector_configs', function (Blueprint $table) {
            $table->dropColumn(['approval_chat_last_status', 'approval_chat_last_error', 'approval_chat_last_at']);
        });
    }
};
