<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // NARRATION ASSETS - registered audio + narration metadata, tied
        // back to their source record (through the run) and submission.
        Schema::create('narration_assets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('run_id');
            $table->unsignedBigInteger('submission_id')->nullable();
            $table->string('kind', 32)->default('audio');
            $table->string('disk', 32);
            $table->string('path');
            $table->text('original_url')->nullable();
            $table->string('mime_type', 128)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('registered_at')->nullable();
            $table->timestamps();

            $table->index('run_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('narration_assets');
    }
};
