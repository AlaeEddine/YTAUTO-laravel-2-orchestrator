<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // EDITORIAL LAYER - configurable, category-agnostic.
        Schema::create('editorial_configs', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('category', 64)->default('default');
            $table->string('language', 12)->default('fr');
            $table->string('audience', 128)->default('general audience');
            $table->string('tone', 64)->default('professional');
            $table->string('video_format', 64)->default('short_video');
            $table->decimal('duration_minutes', 6, 2)->default(1.5);
            $table->string('template_file')->nullable();
            $table->longText('template')->nullable();
            $table->json('validation_rules')->nullable();
            $table->string('narration_language', 12)->default('fr-FR');
            $table->string('narration_voice')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('editorial_configs');
    }
};
