<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            // Optional cap of N runs per fixed window; null cap = no limit, null window = 24 hours.
            if (! Schema::hasColumn('agents', 'run_cap')) {
                $table->unsignedInteger('run_cap')->nullable();
            }
            if (! Schema::hasColumn('agents', 'run_cap_window_hours')) {
                $table->unsignedSmallInteger('run_cap_window_hours')->nullable();
            }
            if (! Schema::hasColumn('agents', 'run_window_count')) {
                $table->unsignedInteger('run_window_count')->default(0);
            }
            if (! Schema::hasColumn('agents', 'run_window_started_at')) {
                $table->timestampTz('run_window_started_at')->nullable();
            }
            if (! Schema::hasColumn('agents', 'run_cap_notified_at')) {
                $table->timestampTz('run_cap_notified_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            $columns = array_values(array_filter(
                ['run_cap', 'run_cap_window_hours', 'run_window_count', 'run_window_started_at', 'run_cap_notified_at'],
                fn (string $column) => Schema::hasColumn('agents', $column),
            ));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
