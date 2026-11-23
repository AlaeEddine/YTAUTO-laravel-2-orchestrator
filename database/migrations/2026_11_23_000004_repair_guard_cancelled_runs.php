<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The first continuous-intake runs were created while the old L4 guard
     * was still loaded in the long-running L2 worker, so they were cancelled
     * on sight. They are not genuine operator cancellations: give them back
     * to the engine. Idempotent - only rows carrying that exact guard message
     * are touched, so a real manual cancellation is never revived.
     */
    public function up(): void
    {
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

        // Defence in depth: a terminal run must never retain a single-flight
        // token, otherwise intake stays blocked forever.
        DB::table('pipeline_runs')
            ->whereIn('status', ['completed', 'failed', 'cancelled', 'awaiting_review'])
            ->whereNotNull('active_token')
            ->update(['active_token' => null, 'active_step' => null]);
    }

    public function down(): void
    {
        // Data repair only: nothing to roll back structurally.
    }
};
