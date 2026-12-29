<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive: the read-only public link to the report of a finished crew run.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('crew_executions', 'share_token')) {
            Schema::table('crew_executions', function (Blueprint $table) {
                $table->string('share_token', 64)->nullable()->unique();
            });
        }

        if (! Schema::hasColumn('crew_executions', 'share_expires_at')) {
            Schema::table('crew_executions', function (Blueprint $table) {
                $table->timestamp('share_expires_at')->nullable();
            });
        }

        if (! Schema::hasColumn('crew_executions', 'share_config')) {
            Schema::table('crew_executions', function (Blueprint $table) {
                $table->jsonb('share_config')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('crew_executions', 'share_token')) {
            Schema::table('crew_executions', function (Blueprint $table) {
                $table->dropUnique(['share_token']);
                $table->dropColumn('share_token');
            });
        }

        foreach (['share_expires_at', 'share_config'] as $column) {
            if (Schema::hasColumn('crew_executions', $column)) {
                Schema::table('crew_executions', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
