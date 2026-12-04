<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive: team-wide emergency stop flag. NULL means agents may run.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('teams', 'agents_halted_at')) {
            return;
        }

        Schema::table('teams', function (Blueprint $table) {
            $table->timestamp('agents_halted_at')->nullable();
            $table->foreignUuid('agents_halted_by_user_id')->nullable()
                ->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('teams', 'agents_halted_at')) {
            return;
        }

        Schema::table('teams', function (Blueprint $table) {
            $table->dropConstrainedForeignId('agents_halted_by_user_id');
            $table->dropColumn('agents_halted_at');
        });
    }
};
