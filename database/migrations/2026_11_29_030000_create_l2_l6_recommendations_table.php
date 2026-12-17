<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Receptions L6, decisions L2 et etat de validite. Tables appartenant a L2. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('l2_l6_recommendations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('l6_recommendation_id')->index();
            $table->string('dedupe_key', 64)->unique('l2_l6_rec_dedupe_unique');
            $table->string('strategy_key', 64);
            $table->string('language', 10)->nullable();
            $table->string('scope', 120)->nullable();
            $table->string('l6_status', 20);
            $table->unsignedInteger('version')->default(1);
            $table->string('payload_hash', 64);
            $table->string('contract_version', 64);
            $table->timestamp('generated_at')->nullable();
            $table->timestamp('received_at')->useCurrent();
            $table->timestamp('expires_at')->nullable()->index();
            $table->string('decision', 16)->default('received'); // received|accepted|rejected|expired
            $table->text('decision_reason')->nullable();
            $table->string('decision_actor', 64)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->decimal('confidence', 5, 2)->nullable();
            $table->unsignedInteger('sample_size')->default(0);
            $table->json('payload');
            $table->json('evidence_summary')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('l2_l6_recommendations');
    }
};
