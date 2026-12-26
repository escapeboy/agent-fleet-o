<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive: markers set when a crew coordinator or QA job fails for good, so
 * tasks:recover-stuck can re-dispatch the missing step a bounded number of times.
 * Crew task executions already have recovery_attempts.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('crew_executions', 'stalled_at')) {
            Schema::table('crew_executions', function (Blueprint $table) {
                $table->timestamp('stalled_at')->nullable();
            });
        }

        if (! Schema::hasColumn('crew_executions', 'recovery_attempts')) {
            Schema::table('crew_executions', function (Blueprint $table) {
                $table->unsignedSmallInteger('recovery_attempts')->default(0);
            });
        }

        if (! Schema::hasColumn('crew_task_executions', 'stalled_at')) {
            Schema::table('crew_task_executions', function (Blueprint $table) {
                $table->timestamp('stalled_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['stalled_at', 'recovery_attempts'] as $column) {
            if (Schema::hasColumn('crew_executions', $column)) {
                Schema::table('crew_executions', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }

        if (Schema::hasColumn('crew_task_executions', 'stalled_at')) {
            Schema::table('crew_task_executions', function (Blueprint $table) {
                $table->dropColumn('stalled_at');
            });
        }
    }
};
