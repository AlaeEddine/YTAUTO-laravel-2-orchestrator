<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One source offer now yields one run per language variant (FR + AR),
        // each driven by its own editorial configuration.
        Schema::table('pipeline_runs', function (Blueprint $table) {
            $table->string('variant', 16)->default('fr')->after('source_table');
        });

        Schema::table('pipeline_runs', function (Blueprint $table) {
            $table->dropUnique('uq_pipeline_source');
            $table->unique(['source_table', 'source_id', 'variant'], 'uq_pipeline_source_variant');
        });
    }

    public function down(): void
    {
        Schema::table('pipeline_runs', function (Blueprint $table) {
            $table->dropUnique('uq_pipeline_source_variant');
            $table->unique(['source_table', 'source_id'], 'uq_pipeline_source');
        });

        Schema::table('pipeline_runs', function (Blueprint $table) {
            $table->dropColumn('variant');
        });
    }
};
