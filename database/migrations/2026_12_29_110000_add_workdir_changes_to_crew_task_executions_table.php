<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crew_task_executions', function (Blueprint $table) {
            // Paths, source labels and commit shas local agent runs of this task changed, merged across attempts.
            $table->jsonb('workdir_changes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('crew_task_executions', function (Blueprint $table) {
            $table->dropColumn('workdir_changes');
        });
    }
};
