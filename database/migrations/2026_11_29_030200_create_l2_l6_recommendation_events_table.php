<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Evenements L2 -> L6 avec etat d'envoi : boucle de retour observable. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('l2_l6_recommendation_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('recommendation_id')->index();
            $table->unsignedBigInteger('l6_recommendation_id')->index();
            $table->string('event', 16);
            $table->string('l2_content_id', 190)->nullable();
            $table->string('l2_content_type', 32)->nullable();
            $table->json('event_payload')->nullable();
            $table->string('event_key', 64)->unique('l2_l6_event_key_unique');
            $table->string('feedback_status', 16)->default('pending'); // pending|sent|failed|skipped
            $table->json('feedback_response')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('l2_l6_recommendation_events');
    }
};
