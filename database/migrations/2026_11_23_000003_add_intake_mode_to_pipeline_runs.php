<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A run started by the continuous generator must not be killed by the
     * "one offer per channel per day" guard: L4 still decides what is
     * uploaded, the generator works through the validated backlog one offer
     * at a time. The first continuous runs were cancelled by that guard and
     * kept a stale token, which blocked every later scan; repair them here
     * so the engine picks them up on its own next tick.
     */
    public function up(): void
    {
        Schema::table('pipeline_runs', function (Blueprint $table) {
            $table->string('intake_mode', 24)->nullable()->after('variant');
        });

        // Wrongly cancelled continuous runs: put them back in the queue.
        DB::table('pipeline_runs')
            ->where('status', 'cancelled')
            ->where('error_message', 'like', '%sélection quotidienne L4%')
            ->update([
                'status' => 'new',
                'current_step' => 'generate_script',
                'intake_mode' => 'continuous',
                'active_token' => null,
                'active_step' => null,
                'error_message' => null,
                'error_context' => null,
                'step_updated_at' => now(),
                'updated_at' => now(),
            ]);

        // A terminal run must never keep a token: it blocked intake forever.
        DB::table('pipeline_runs')
            ->whereIn('status', ['completed', 'failed', 'cancelled'])
            ->whereNotNull('active_token')
            ->update(['active_token' => null, 'active_step' => null]);
    }

    public function down(): void
    {
        Schema::table('pipeline_runs', function (Blueprint $table) {
            $table->dropColumn('intake_mode');
        });
    }
};
