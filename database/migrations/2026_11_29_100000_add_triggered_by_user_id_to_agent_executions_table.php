<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive: records which person started a manually triggered agent run.
 * Existing rows stay NULL (shown as "System").
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('agent_executions', 'triggered_by_user_id')) {
            return;
        }

        Schema::table('agent_executions', function (Blueprint $table) {
            $table->foreignUuid('triggered_by_user_id')->nullable()->after('team_id')
                ->constrained('users')->nullOnDelete();
            $table->index('triggered_by_user_id', 'idx_agent_executions_triggered_by');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('agent_executions', 'triggered_by_user_id')) {
            return;
        }

        Schema::table('agent_executions', function (Blueprint $table) {
            $table->dropIndex('idx_agent_executions_triggered_by');
            $table->dropConstrainedForeignId('triggered_by_user_id');
        });
    }
};
