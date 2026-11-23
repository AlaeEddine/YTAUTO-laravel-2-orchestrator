<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One run must never have two script jobs in flight. The token is
     * written atomically when a step is dispatched and checked when the
     * job starts: a stale duplicate becomes a no-op instead of spending
     * another ~10 minutes of LLM/CPU.
     */
    public function up(): void
    {
        Schema::table('pipeline_runs', function (Blueprint $table) {
            $table->string('active_token', 64)->nullable()->after('step_attempts');
            $table->string('active_step', 48)->nullable()->after('active_token');
            $table->index(['active_token', 'active_step'], 'idx_pipeline_active_job');
        });
    }

    public function down(): void
    {
        Schema::table('pipeline_runs', function (Blueprint $table) {
            $table->dropIndex('idx_pipeline_active_job');
            $table->dropColumn(['active_token', 'active_step']);
        });
    }
};
