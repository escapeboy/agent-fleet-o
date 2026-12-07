<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            if (! Schema::hasColumn('agents', 'mcp_endpoint_enabled')) {
                // Off by default: an agent only gets its own /mcp/agents/{agent} endpoint when switched on.
                $table->boolean('mcp_endpoint_enabled')->default(false);
            }
        });
    }

    public function down(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            if (Schema::hasColumn('agents', 'mcp_endpoint_enabled')) {
                $table->dropColumn('mcp_endpoint_enabled');
            }
        });
    }
};
