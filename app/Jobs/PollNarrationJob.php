<?php

namespace App\Jobs;

use App\Enums\NarrationPhase;
use App\Enums\PipelineStatus;
use App\Models\NarrationSubmission;
use App\Models\PipelineEvent;
use App\Models\PipelineRun;
use App\Models\ProcessingSetting;
use App\Services\Pipeline\PipelineDispatcher;
use App\Services\Pipeline\PipelineOrchestrator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Poll the narration module for a submitted job. Not finished yet ->
 * re-dispatch self after the configured interval (self-chaining keeps
 * everything inside the restart-safe database queue). Completed ->
 * asset registration. Failed -> explicit failure with the module's error.
 */
class PollNarrationJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1; // self-chaining instead of framework retries

    public function __construct(
        public readonly int $runId,
        public readonly int $submissionId,
        public readonly ?string $token = null,
    ) {}

    public function handle(\App\Contracts\NarrationGateway $gateway): void
    {
        $run = PipelineRun::find($this->runId);

        if ($run === null || $run->status === PipelineStatus::Completed) {
            return;
        }

        if (! PipelineDispatcher::owns($run, $this->token)) {
            return;
        }

        if ($run->status !== PipelineStatus::GeneratingNarration && $run->status !== PipelineStatus::RegisteringAssets) {
            return; // run was failed/cancelled/retried elsewhere
        }

        $submission = NarrationSubmission::where('run_id', $run->id)->find($this->submissionId);

        if ($submission === null || $submission->external_id === null) {
            PipelineOrchestrator::markFailed($run, 'await_narration', 'Submission row or external id missing (id '.$this->submissionId.').');

            return;
        }

        $settings = ProcessingSetting::current();

        try {
            $status = $gateway->status($submission->external_id);
            $submission->forceFill([
                'phase' => $status->phase,
                'status_payload' => $status->payload,
                'connection_errors' => 0,
            ])->save();
        } catch (\App\Integration\Exceptions\NarrationIntegrationException $e) {
            $tolerated = max(1, (int) config('narration.poll.max_connection_errors', 10));

            $errors = (int) $submission->connection_errors + 1;

            if ($errors <= $tolerated) {
                $submission->forceFill(['connection_errors' => $errors])->save();

                PipelineEvent::log($run->id, 'await_narration', 'poll_error', 'Transient polling error ('.$errors.'/'.$tolerated.'): '.$e->getMessage(), [], 'warning');

                PipelineDispatcher::pollNarration(
                    $run->id,
                    $submission->id,
                    max(5, $settings->poll_interval_seconds),
                    $this->token
                );

                return;
            }

            PipelineOrchestrator::markFailed($run, 'await_narration', 'Polling failed repeatedly: '.$e->getMessage(), ['submission_id' => $submission->id, 'external_id' => $submission->external_id]);
            PipelineDispatcher::release($run, $this->token);

            return;
        }

        if ($status->isCompleted()) {
            $submission->forceFill(['completed_at' => now()])->save();

            PipelineEvent::log($run->id, 'await_narration', 'completed', 'Narration module reports completion for job '.$submission->external_id.'.');

            PipelineDispatcher::registerAssets($run->id, $submission->id, $this->token);

            return;
        }

        if ($status->isFailed()) {
            $submission->forceFill([
                'failed_at' => now(),
                'error_message' => $status->error ?? 'narration module reported: '.$status->rawStatus,
            ])->save();

            PipelineOrchestrator::markFailed($run, 'await_narration', 'Narration module failed the job'.($status->error !== null ? ': '.$status->error : ''), [
                'submission_id' => $submission->id,
                'external_id' => $submission->external_id,
                'raw_status' => $status->rawStatus,
            ]);
            PipelineDispatcher::release($run, $this->token);

            return;
        }

        // Still generating: enforce the maximum generation window.
        $maxMinutes = max(1, $settings->max_poll_minutes);
        $startedAt = $submission->poll_started_at ?? $submission->submitted_at ?? now();

        if (now()->diffInMinutes($startedAt) >= $maxMinutes) {
            $submission->forceFill(['error_message' => 'generation exceeded '.$maxMinutes.' minutes'])->save();

            PipelineOrchestrator::markFailed($run, 'await_narration', 'Narration generation exceeded the configured maximum of '.$maxMinutes.' minutes.');
            PipelineDispatcher::release($run, $this->token);

            return;
        }

        $run->forceFill(['step_updated_at' => now()])->save();

        PipelineDispatcher::pollNarration(
            $run->id,
            $submission->id,
            max(5, $settings->poll_interval_seconds),
            $this->token
        );
    }

    public function failed(\Throwable $e): void
    {
        $run = PipelineRun::find($this->runId);

        if ($run !== null) {
            PipelineOrchestrator::markFailed($run, 'await_narration', 'Job crashed: '.$e->getMessage());
            PipelineDispatcher::release($run, $this->token);
        }
    }
}
