<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Storage for the superadmin Security and Audit pages and the borrowing
 * policy read by Transactions:
 *
 * - system_settings: small JSON documents by key (security policy, borrowing
 *   policy). One row per document, so a new setting needs no migration.
 * - auth_audit_events: successful sign-ins and sign-outs.
 * - failed_login_attempts (existing table, indexed here): rejected sign-ins with the reason, for the
 *   Security page (and the per-account lockout window).
 * - request_audit_events: one row per write (POST/PUT/PATCH/DELETE) made by a
 *   signed-in user. Reads are not recorded: they would flood the trail.
 *
 * The user's name and role are copied onto audit rows so the trail stays
 * readable after an account is renamed or removed.
 *
 * Plain columns only, so it runs on PostgreSQL (hosted), MySQL (local) and
 * SQLite (tests). Guarded so a partial run can be retried.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('system_settings')) {
            Schema::create('system_settings', function (Blueprint $table) {
                $table->string('key', 64)->primary();
                $table->text('value');
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('auth_audit_events')) {
            Schema::create('auth_audit_events', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('action', 20); // login | logout
                $table->string('user_name')->nullable();
                $table->string('user_role', 20)->nullable();
                $table->string('email')->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->string('user_agent', 512)->nullable();
                $table->timestamp('occurred_at');

                $table->index('occurred_at');
                $table->index(['user_id', 'occurred_at']);
            });
        }

        // failed_login_attempts already exists (2026_06_05 audit migration:
        // ip, email, reason, risk, occurred_at, user_agent). Index it for the
        // per-account lockout check and the newest-first list.
        if (Schema::hasTable('failed_login_attempts')
            && !Schema::hasIndex('failed_login_attempts', ['email', 'occurred_at'])) {
            Schema::table('failed_login_attempts', function (Blueprint $table) {
                $table->index(['email', 'occurred_at']);
                $table->index('occurred_at');
            });
        }

        if (!Schema::hasTable('request_audit_events')) {
            Schema::create('request_audit_events', function (Blueprint $table) {
                $table->id();
                $table->uuid('request_id');
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('user_name')->nullable();
                $table->string('user_role', 20)->nullable();
                $table->string('method', 10);
                $table->string('path', 255);
                $table->unsignedSmallInteger('status_code');
                $table->unsignedInteger('response_time_ms');
                $table->string('ip_address', 45)->nullable();
                $table->string('user_agent', 512)->nullable();
                $table->timestamp('occurred_at');

                $table->index('occurred_at');
                $table->index(['user_id', 'occurred_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('request_audit_events');
        if (Schema::hasIndex('failed_login_attempts', ['email', 'occurred_at'])) {
            Schema::table('failed_login_attempts', function (Blueprint $table) {
                $table->dropIndex(['email', 'occurred_at']);
                $table->dropIndex(['occurred_at']);
            });
        }
        Schema::dropIfExists('auth_audit_events');
        Schema::dropIfExists('system_settings');
    }
};
