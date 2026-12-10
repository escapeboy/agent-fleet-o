<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('team_user', function (Blueprint $table) {
            if (! Schema::hasColumn('team_user', 'budget_warned_at')) {
                // When the member's monthly spend warning was last sent (dedupes per calendar month).
                $table->timestampTz('budget_warned_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('team_user', function (Blueprint $table) {
            if (Schema::hasColumn('team_user', 'budget_warned_at')) {
                $table->dropColumn('budget_warned_at');
            }
        });
    }
};
