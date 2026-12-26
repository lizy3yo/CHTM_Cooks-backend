<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row for every record the sample data switch adds (App\Services\SampleData),
 * so switching it off removes exactly those records and nothing else.
 *
 * Plain columns, so it runs on PostgreSQL, MySQL and SQLite. Guarded.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sample_records')) return;

        Schema::create('sample_records', function (Blueprint $table) {
            $table->id();
            $table->string('record_type', 40);
            $table->unsignedBigInteger('record_id');
            $table->timestamp('created_at');

            $table->unique(['record_type', 'record_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sample_records');
    }
};
