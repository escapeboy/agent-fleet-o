<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            // Optional cheaper provider/model used once spend reaches the threshold of the cap.
            if (! Schema::hasColumn('agents', 'budget_saver_provider')) {
                $table->string('budget_saver_provider', 50)->nullable();
            }
            if (! Schema::hasColumn('agents', 'budget_saver_model')) {
                $table->string('budget_saver_model', 100)->nullable();
            }
            if (! Schema::hasColumn('agents', 'budget_saver_threshold_pct')) {
                // null = default (80%).
                $table->unsignedTinyInteger('budget_saver_threshold_pct')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            $columns = array_values(array_filter(
                ['budget_saver_provider', 'budget_saver_model', 'budget_saver_threshold_pct'],
                fn (string $column) => Schema::hasColumn('agents', $column),
            ));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
