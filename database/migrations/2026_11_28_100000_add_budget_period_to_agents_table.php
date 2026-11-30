<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            if (! Schema::hasColumn('agents', 'budget_period')) {
                // null = lifetime cap (never resets); 'daily' or 'monthly' reset at UTC boundaries.
                $table->string('budget_period', 16)->nullable();
            }
            if (! Schema::hasColumn('agents', 'budget_period_started_at')) {
                $table->timestampTz('budget_period_started_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            $columns = array_values(array_filter(
                ['budget_period', 'budget_period_started_at'],
                fn (string $column) => Schema::hasColumn('agents', $column),
            ));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
