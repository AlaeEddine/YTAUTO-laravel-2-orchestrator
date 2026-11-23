<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // PIPELINE RUNS - one row per processed source record.
        // Duplicate prevention: unique (source_table, source_id).
        Schema::create('pipeline_runs', function (Blueprint $table) {
            $table->id();
            $table->string('source_id', 128);
            $table->string('source_table', 128);
            $table->string('source_fingerprint', 64);
            $table->json('source_snapshot');
            $table->string('category', 64)->nullable();
            $table->unsignedInteger('editorial_config_id')->nullable();
            $table->unsignedInteger('llm_provider_id')->nullable();
            $table->string('status', 32)->index();
            $table->string('current_step', 48)->nullable();
            $table->unsignedInteger('step_attempts')->default(0);
            $table->text('error_message')->nullable();
            $table->json('error_context')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('step_updated_at')->nullable();
            $table->timestamps();

            $table->unique(['source_table', 'source_id'], 'uq_pipeline_source');
            $table->index('step_updated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pipeline_runs');
    }
};
