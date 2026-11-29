<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Historique structuré : recommendation L6 -> run/script L2 generates. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('l2_l6_recommendation_usages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('recommendation_id')->index();
            $table->unsignedBigInteger('l6_recommendation_id')->index();
            $table->unsignedBigInteger('pipeline_run_id')->nullable();
            $table->unsignedBigInteger('generated_script_id')->nullable();
            $table->string('language', 10);
            $table->string('injection_point', 48);
            $table->json('applied_directives');
            $table->string('result', 16)->default('applied'); // applied|rollback|ignored
            $table->string('l6_feedback_state', 16)->default('pending');
            $table->timestamps();

            $table->unique(
                ['recommendation_id', 'generated_script_id', 'injection_point'],
                'l2_l6_usage_idem'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('l2_l6_recommendation_usages');
    }
};
