<?php

namespace Tests\Feature;

use App\Enums\PipelineStatus;
use App\Jobs\GenerateScriptJob;
use App\Jobs\ValidateScriptJob;
use App\Models\PipelineRun;
use App\Services\Pipeline\PipelineDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * A run must never have two script jobs in flight. This is the guard that
 * was missing when a manual retry, the watchdog and a validation repair
 * all queued GenerateScriptJob for the same run.
 */
class PipelineDispatcherTest extends TestCase
{
    use RefreshDatabase;

    private function makeRun(): PipelineRun
    {
        return PipelineRun::create([
            'source_id' => '9001',
            'source_table' => 'job_offers_published',
            'source_fingerprint' => PipelineRun::fingerprint('job_offers_published', '9001'),
            'source_snapshot' => ['id' => 9001, 'title' => 'Test'],
            'category' => 'job_offer',
            'status' => PipelineStatus::GeneratingScript,
            'current_step' => 'generate_script',
            'step_attempts' => 0,
        ]);
    }

    public function test_a_second_generation_without_the_current_token_is_ignored(): void
    {
        Queue::fake();
        $run = $this->makeRun();

        $this->assertTrue(PipelineDispatcher::generate($run->id));
        $first = $run->fresh()->active_token;
        $this->assertNotNull($first);

        // Exact situation observed on run 6: retry + watchdog + repair.
        $this->assertFalse(PipelineDispatcher::generate($run->id));
        $this->assertFalse(PipelineDispatcher::generate($run->id, ['violation']));
        $this->assertFalse(PipelineDispatcher::validate($run->id, 1));

        Queue::assertPushed(GenerateScriptJob::class, 1);
        Queue::assertPushed(ValidateScriptJob::class, 0);
        $this->assertSame($first, $run->fresh()->active_token);
    }

    public function test_the_finished_job_hands_over_to_the_next_step(): void
    {
        Queue::fake();
        $run = $this->makeRun();

        PipelineDispatcher::generate($run->id);
        $token = $run->fresh()->active_token;

        $this->assertTrue(PipelineDispatcher::validate($run->id, 42, $token));
        Queue::assertPushed(ValidateScriptJob::class, 1);
        $this->assertNotSame($token, $run->fresh()->active_token);
        $this->assertSame('validate_script', $run->fresh()->active_step);
    }

    public function test_a_stale_job_is_a_no_op_and_force_recovery_replaces_the_token(): void
    {
        Queue::fake();
        $run = $this->makeRun();

        PipelineDispatcher::generate($run->id);
        $stale = $run->fresh()->active_token;

        PipelineDispatcher::generate($run->id, null, null, true);
        $current = $run->fresh()->active_token;

        $this->assertNotSame($stale, $current);
        $this->assertFalse(PipelineDispatcher::owns($run->fresh(), $stale));
        $this->assertTrue(PipelineDispatcher::owns($run->fresh(), $current));
        Queue::assertPushed(GenerateScriptJob::class, 2); // initial + forced recovery
    }

    public function test_legacy_jobs_without_token_still_run(): void
    {
        $run = $this->makeRun();

        $this->assertTrue(PipelineDispatcher::owns($run, null));
    }
}
