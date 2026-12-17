<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Refresh-token rotation and an absolute lifetime for sessions.
 *
 * - refresh_jti: id of the one refresh token the session currently accepts;
 *   every refresh issues a new one. Presenting an older token (reuse of a
 *   stolen one) ends the session. previous_refresh_jti/refresh_rotated_at
 *   allow the token just replaced for a few seconds, so two tabs refreshing
 *   together do not sign the person out.
 * - expires_at: hard end of the session ("Keep me signed in" = 30 days from
 *   sign-in), whatever the activity.
 *
 * Plain nullable columns, so it runs on PostgreSQL, MySQL and SQLite. Guarded.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('user_sessions')) return;

        foreach ([
            'refresh_jti' => fn (Blueprint $t) => $t->string('refresh_jti', 64)->nullable(),
            'previous_refresh_jti' => fn (Blueprint $t) => $t->string('previous_refresh_jti', 64)->nullable(),
            'refresh_rotated_at' => fn (Blueprint $t) => $t->timestamp('refresh_rotated_at')->nullable(),
            'expires_at' => fn (Blueprint $t) => $t->timestamp('expires_at')->nullable(),
        ] as $column => $define) {
            if (!Schema::hasColumn('user_sessions', $column)) {
                Schema::table('user_sessions', fn (Blueprint $table) => $define($table));
            }
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('user_sessions')) return;

        foreach (['refresh_jti', 'previous_refresh_jti', 'refresh_rotated_at', 'expires_at'] as $column) {
            if (Schema::hasColumn('user_sessions', $column)) {
                Schema::table('user_sessions', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
