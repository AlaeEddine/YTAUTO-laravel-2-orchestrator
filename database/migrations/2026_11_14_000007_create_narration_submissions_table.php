<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // NARRATION SUBMISSIONS - one row per call to the Livliv narration
        // module's submit endpoint; tracks the external job id and phase.
        // Unique (run_id, external_id) prevents duplicate submissions being
        // double-registered when a retry races with an original call.
        Schema::create('narration_submissions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('run_id');
            $table->unsignedBigInteger('script_id')->nullable();
            $table->string('external_id', 128)->nullable();
            $table->string('language', 12)->nullable();
            $table->string('voice', 64)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->string('phase', 24)->default('pending');
            $table->json('status_payload')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->unsignedInteger('connection_errors')->default(0);
            $table->timestamp('poll_started_at')->nullable();
            $table->timestamps();

            $table->index('run_id');
            $table->index('phase');
            $table->unique(['run_id', 'external_id'], 'uq_submission_external');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('narration_submissions');
    }
};
