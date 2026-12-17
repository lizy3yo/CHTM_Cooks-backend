<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Server-side record of each sign-in, so the Security page can end sessions
 * (Force Logout) and the idle timeout can be enforced.
 *
 * Tokens carry the session id (`sid`); every authenticated request checks the
 * row. `remember` marks "Keep me signed in" sessions, which the idle timeout
 * skips. users.sessions_revoked_at ends every token issued before it,
 * including tokens from before sessions were recorded.
 *
 * Plain columns, so it runs on PostgreSQL, MySQL and SQLite. Guarded.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('user_sessions')) {
            Schema::create('user_sessions', function (Blueprint $table) {
                $table->string('id', 64)->primary();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->boolean('remember')->default(false);
                $table->string('ip_address', 45)->nullable();
                $table->string('user_agent', 512)->nullable();
                $table->timestamp('created_at');
                $table->timestamp('last_activity_at');
                $table->timestamp('revoked_at')->nullable();
                $table->string('revoked_reason', 40)->nullable();

                $table->index(['user_id', 'revoked_at']);
                $table->index('last_activity_at');
            });
        }

        if (!Schema::hasColumn('users', 'sessions_revoked_at')) {
            Schema::table('users', function (Blueprint $table) {
                $table->timestamp('sessions_revoked_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_sessions');
        if (Schema::hasColumn('users', 'sessions_revoked_at')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('sessions_revoked_at');
            });
        }
    }
};
