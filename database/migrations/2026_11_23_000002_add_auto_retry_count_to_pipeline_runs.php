<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Durable watchdog budget. Counting `retry` events against the run's
     * updated_at was not reliable: every step save moved updated_at past the
     * event, so the cap never triggered (and, before that, old retries
     * blocked recovery forever). A counter on the run itself cannot be
     * reset by an unrelated save.
     */
    public function up(): void
    {
        Schema::table('pipeline_runs', function (Blueprint $table) {
            $table->unsignedInteger('auto_retry_count')->default(0)->after('step_attempts');
        });
    }

    public function down(): void
    {
        Schema::table('pipeline_runs', function (Blueprint $table) {
            $table->dropColumn('auto_retry_count');
        });
    }
};
