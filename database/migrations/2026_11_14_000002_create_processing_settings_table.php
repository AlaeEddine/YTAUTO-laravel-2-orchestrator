<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('processing_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('auto_enabled')->default(true);
            $table->unsignedInteger('frequency_minutes')->default(5);
            $table->unsignedInteger('batch_size')->default(20);
            $table->boolean('review_required')->default(false);
            $table->unsignedInteger('script_max_attempts')->default(3);
            $table->unsignedInteger('narration_submit_max_attempts')->default(3);
            $table->unsignedInteger('poll_interval_seconds')->default(15);
            $table->unsignedInteger('max_poll_minutes')->default(60);
            $table->unsignedInteger('stall_minutes')->default(30);
            $table->timestamp('last_scan_at')->nullable();
            $table->json('last_scan_result')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('processing_settings');
    }
};
