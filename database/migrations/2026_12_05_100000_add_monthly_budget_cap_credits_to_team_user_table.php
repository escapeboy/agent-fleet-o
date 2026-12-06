<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive: optional monthly spend cap (in credits) per team member.
 * Existing rows stay NULL, which means no cap.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('team_user', 'monthly_budget_cap_credits')) {
            return;
        }

        Schema::table('team_user', function (Blueprint $table) {
            $table->unsignedInteger('monthly_budget_cap_credits')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('team_user', 'monthly_budget_cap_credits')) {
            return;
        }

        Schema::table('team_user', function (Blueprint $table) {
            $table->dropColumn('monthly_budget_cap_credits');
        });
    }
};
