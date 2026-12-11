<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'email_undeliverable_at')) {
                // When the mail server permanently rejected this address (cleared when the email changes).
                $table->timestampTz('email_undeliverable_at')->nullable();
            }

            if (! Schema::hasColumn('users', 'email_undeliverable_reason')) {
                $table->string('email_undeliverable_reason', 255)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'email_undeliverable_reason')) {
                $table->dropColumn('email_undeliverable_reason');
            }

            if (Schema::hasColumn('users', 'email_undeliverable_at')) {
                $table->dropColumn('email_undeliverable_at');
            }
        });
    }
};
