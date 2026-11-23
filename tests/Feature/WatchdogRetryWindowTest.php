<?php

namespace Tests\Feature;

use App\Enums\PipelineStatus;
use App\Jobs\GenerateScriptJob;
use App\Jobs\SubmitNarrationJob;
use App\Models\GeneratedScript;
use App\Models\PipelineEvent;
use App\Models\PipelineRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The watchdog must never leave a failed run parked, its retry budget must
 * be durable, and terminal runs (cancelled / awaiting review) must be
 * skipped so the NEXT run advances instead of being relaunched.
 */
class WatchdogRetryWindowTest extends TestCase
{
    use RefreshDatabase;

    private function makeRun(PipelineStatus $status, string $sourceId): PipelineRun
    {
        $run = PipelineRun::create([
            'source_id' => $sourceId,
            'source_table' => 'job_offers_published',
            'source_fingerprint' => PipelineRun::fingerprint('job_offers_published', $sourceId),
            'source_snapshot' => ['id' => $sourceId],
            'category' => 'job_offer',
            'status' => $status,
            'current_step' => 'await_narration',
            'step_attempts' => 0,
        ]);
        DB::table('pipeline_runs')->where('id', $run->id)->update([
            'updated_at' => now()->subMinutes(3),
            'step_updated_at' => now()->subMinutes(3),
            'created_at' => now()->subMinutes(3),
        ]);

        GeneratedScript::create([
            'run_id' => $run->id,
            'language' => 'ar',
            'title' => 'Script de test',
            'body' => str_repeat('كلمة ', 50),
            'review_status' => 'approved',
            'validation_report' => ['passed' => true],
        ]);

        return $run;
    }

    public function test_old_retry_events_do_not_disable_auto_recovery(): void
    {
        Queue::fake();
        $run = $this->makeRun(PipelineStatus::Failed, '9002');

        // Four retries from earlier incidents used to exceed the cap forever.
        for ($i = 0; $i < 4; $i++) {
            DB::table('pipeline_events')->insert([
                'run_id' => $run->id,
                'step' => 'validate_script',
                'status' => 'retry',
                'message' => 'Retry requested for step validate_script',
                'created_at' => now()->subDay(),
            ]);
        }
        $this->assertSame(4, PipelineEvent::where('run_id', $run->id)->where('status', 'retry')->count());

        Artisan::call('pipeline:watchdog');

        Queue::assertPushed(SubmitNarrationJob::class, 1);
        $this->assertSame(PipelineStatus::SubmittingNarration, $run->fresh()->status);
        $this->assertSame(1, (int) $run->fresh()->auto_retry_count);
    }

    public function test_durable_budget_stops_recovery_and_logs_once(): void
    {
        Queue::fake();
        config(['pipeline.auto_retry_max' => 2]);
        $run = $this->makeRun(PipelineStatus::Failed, '9003');
        DB::table('pipeline_runs')->where('id', $run->id)->update([
            'auto_retry_count' => 2,
            'updated_at' => now()->subMinutes(3),
        ]);

        Artisan::call('pipeline:watchdog');
        Artisan::call('pipeline:watchdog');

        Queue::assertPushed(SubmitNarrationJob::class, 0);
        $this->assertSame(PipelineStatus::Failed, $run->fresh()->status);
        $this->assertSame(2, (int) $run->fresh()->auto_retry_count);
        $this->assertSame(1, PipelineEvent::where('run_id', $run->id)->where('status', 'retry_exhausted')->count());
    }

    public function test_budget_is_spent_one_per_intervention(): void
    {
        Queue::fake();
        config(['pipeline.auto_retry_max' => 3]);
        $run = $this->makeRun(PipelineStatus::Failed, '9004');
        DB::table('pipeline_runs')->where('id', $run->id)->update([
            'auto_retry_count' => 2,
            'updated_at' => now()->subMinutes(3),
        ]);

        Artisan::call('pipeline:watchdog');

        Queue::assertPushed(SubmitNarrationJob::class, 1);
        $this->assertSame(3, (int) $run->fresh()->auto_retry_count);

        DB::table('pipeline_runs')->where('id', $run->id)->update([
            'status' => PipelineStatus::Failed->value,
            'updated_at' => now()->subMinutes(3),
        ]);

        // The budget is now spent: no further recovery for this run.
        Artisan::call('pipeline:watchdog');

        Queue::assertPushed(SubmitNarrationJob::class, 1);
        $this->assertSame(3, (int) $run->fresh()->auto_retry_count);
    }

    public function test_manual_retry_resets_the_watchdog_budget(): void
    {
        Queue::fake();
        config(['pipeline.auto_retry_max' => 2]);
        $run = $this->makeRun(PipelineStatus::Failed, '9008');
        DB::table('pipeline_runs')->where('id', $run->id)->update([
            'auto_retry_count' => 2,
            'updated_at' => now()->subMinutes(3),
        ]);

        Artisan::call('pipeline:retry', ['run' => $run->id]);

        $this->assertSame(0, (int) $run->fresh()->auto_retry_count);
        Queue::assertPushed(SubmitNarrationJob::class, 1);
    }

    public function test_cancelled_run_is_left_terminal_and_next_run_is_started(): void
    {
        Queue::fake();
        $cancelled = $this->makeRun(PipelineStatus::Cancelled, '9005');
        $next = $this->makeRun(PipelineStatus::Pending, '9006');

        Artisan::call('pipeline:watchdog');

        // Run 9005 is terminal: it must NOT be relaunched.
        $this->assertSame(PipelineStatus::Cancelled, $cancelled->fresh()->status);
        $this->assertSame(0, (int) $cancelled->fresh()->auto_retry_count);
        Queue::assertPushed(SubmitNarrationJob::class, 0);

        // Run 9006 is the next one: its generation job is (re)started.
        Queue::assertPushed(GenerateScriptJob::class, 1);
        $this->assertNotNull($next->fresh()->active_token);
    }

    public function test_awaiting_review_run_is_left_terminal(): void
    {
        Queue::fake();
        $review = $this->makeRun(PipelineStatus::AwaitingReview, '9007');

        Artisan::call('pipeline:watchdog');

        $this->assertSame(PipelineStatus::AwaitingReview, $review->fresh()->status);
        $this->assertSame(0, (int) $review->fresh()->auto_retry_count);
        Queue::assertPushed(SubmitNarrationJob::class, 0);
    }
}
