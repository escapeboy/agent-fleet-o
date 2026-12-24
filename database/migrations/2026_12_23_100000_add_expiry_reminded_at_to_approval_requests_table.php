<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('approval_requests', function (Blueprint $table) {
            if (! Schema::hasColumn('approval_requests', 'expiry_reminded_at')) {
                // When approvers were reminded that this request expires soon (once per request).
                $table->timestampTz('expiry_reminded_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('approval_requests', function (Blueprint $table) {
            if (Schema::hasColumn('approval_requests', 'expiry_reminded_at')) {
                $table->dropColumn('expiry_reminded_at');
            }
        });
    }
};
