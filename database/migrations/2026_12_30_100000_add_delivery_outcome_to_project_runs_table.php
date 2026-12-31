<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_runs', function (Blueprint $table) {
            // Null means no recorded delivery outcome.
            $table->string('delivery_status', 20)->nullable();
            $table->string('delivery_error', 50)->nullable();
            $table->timestamp('delivery_attempted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('project_runs', function (Blueprint $table) {
            $table->dropColumn(['delivery_status', 'delivery_error', 'delivery_attempted_at']);
        });
    }
};
