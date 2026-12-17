<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pending two-step sign-ins ("Require 2FA" on the Security page): after the
 * password is accepted, a 6-digit code is emailed and the sign-in finishes
 * only when it is entered. Only a hash of the code is stored.
 *
 * Plain columns, so it runs on PostgreSQL, MySQL and SQLite. Guarded.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('two_factor_challenges')) return;

        Schema::create('two_factor_challenges', function (Blueprint $table) {
            $table->string('id', 64)->primary();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('code_hash');
            $table->boolean('remember')->default(false);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedTinyInteger('sends')->default(1);
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('last_sent_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('created_at');

            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('two_factor_challenges');
    }
};
