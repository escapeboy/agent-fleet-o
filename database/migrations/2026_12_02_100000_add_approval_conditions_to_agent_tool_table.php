<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional argument conditions for approval_mode=auto: a call asks for approval
 * (or is refused) only when its arguments match one of the rules. NULL = no
 * conditions, so existing rows keep their behaviour.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_tool', function (Blueprint $table) {
            $table->json('approval_conditions')->nullable()->after('approval_timeout_action');
        });
    }

    public function down(): void
    {
        Schema::table('agent_tool', function (Blueprint $table) {
            $table->dropColumn('approval_conditions');
        });
    }
};
