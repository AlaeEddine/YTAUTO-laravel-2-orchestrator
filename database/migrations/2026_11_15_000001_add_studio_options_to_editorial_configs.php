<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Optional per-config studio selection (payload v2). Nullable: configs
     * without options keep using the global config/narration.php values.
     */
    public function up(): void
    {
        Schema::table('editorial_configs', function (Blueprint $table) {
            $table->json('studio_options')->nullable()->after('narration_voice');
        });
    }

    public function down(): void
    {
        Schema::table('editorial_configs', function (Blueprint $table) {
            $table->dropColumn('studio_options');
        });
    }
};
