<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // GENERATED SCRIPTS - editorial content + generation metadata,
        // kept separate from source records. History preserved: validation
        // retries insert a new row rather than overwriting.
        Schema::create('generated_scripts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('run_id');
            $table->unsignedInteger('editorial_config_id')->nullable();
            $table->unsignedInteger('llm_provider_id')->nullable();
            $table->string('language', 12);
            $table->string('title');
            $table->longText('body');
            $table->string('output_format', 64)->default('short_video');
            $table->decimal('estimated_duration_minutes', 6, 2)->nullable();
            $table->string('review_status', 16)->default('pending');
            $table->string('reviewed_by', 128)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->boolean('edited_manually')->default(false);
            $table->longText('generation_prompt')->nullable();
            $table->json('generation_metadata')->nullable();
            $table->json('validation_report')->nullable();
            $table->timestamp('validated_at')->nullable();
            $table->timestamps();

            $table->index('run_id');
            $table->index('review_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('generated_scripts');
    }
};
