<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            if (! Schema::hasColumn('agents', 'budget_warned_at')) {
                // When the budget threshold warning was last sent (dedupes per budget period).
                $table->timestampTz('budget_warned_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            if (Schema::hasColumn('agents', 'budget_warned_at')) {
                $table->dropColumn('budget_warned_at');
            }
        });
    }
};
