<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // PIPELINE EVENTS - execution history / audit log.
        Schema::create('pipeline_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('run_id')->nullable()->index();
            $table->string('step', 48);
            $table->string('status', 24);
            $table->string('level', 16)->default('info');
            $table->text('message');
            $table->json('context')->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pipeline_events');
    }
};
