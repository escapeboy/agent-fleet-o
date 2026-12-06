<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive: optional per-run credit cap for crews, copied to each run.
 * NULL means no per-run cap (only the team budget applies).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('crews', 'max_credits_per_run')) {
            Schema::table('crews', function (Blueprint $table) {
                $table->unsignedInteger('max_credits_per_run')->nullable();
            });
        }

        if (! Schema::hasColumn('crew_executions', 'max_credits_per_run')) {
            Schema::table('crew_executions', function (Blueprint $table) {
                $table->unsignedInteger('max_credits_per_run')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('crews', 'max_credits_per_run')) {
            Schema::table('crews', function (Blueprint $table) {
                $table->dropColumn('max_credits_per_run');
            });
        }

        if (Schema::hasColumn('crew_executions', 'max_credits_per_run')) {
            Schema::table('crew_executions', function (Blueprint $table) {
                $table->dropColumn('max_credits_per_run');
            });
        }
    }
};
