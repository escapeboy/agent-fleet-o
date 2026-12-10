<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('team_provider_credentials', function (Blueprint $table) {
            if (! Schema::hasColumn('team_provider_credentials', 'rejected_at')) {
                // When the provider last answered 401 for this team key (cleared when the key is replaced).
                $table->timestampTz('rejected_at')->nullable();
            }

            if (! Schema::hasColumn('team_provider_credentials', 'rejected_reason')) {
                $table->string('rejected_reason', 255)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('team_provider_credentials', function (Blueprint $table) {
            if (Schema::hasColumn('team_provider_credentials', 'rejected_reason')) {
                $table->dropColumn('rejected_reason');
            }

            if (Schema::hasColumn('team_provider_credentials', 'rejected_at')) {
                $table->dropColumn('rejected_at');
            }
        });
    }
};
