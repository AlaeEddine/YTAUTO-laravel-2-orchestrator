<?php

namespace App\Console\Commands;

use App\Jobs\GenerateScriptJob;
use App\Jobs\PollNarrationJob;
use App\Jobs\RegisterAssetsJob;
use App\Jobs\SubmitNarrationJob;
use App\Jobs\ValidateScriptJob;
use App\Models\PipelineRun;
use App\Models\ProcessingSetting;
use App\Services\Pipeline\PipelineDispatcher;
use App\Services\Pipeline\PipelineOrchestrator;
use Illuminate\Console\Command;

class PipelineRetryCommand extends Command
{
    protected $signature = 'pipeline:retry {run : Pipeline run id} {--from=}';

    protected $description = 'Retry a failed pipeline run from its failed step (work already committed is kept)';

    public function handle(): int
    {
        $run = PipelineRun::find((int) $this->argument('run'));

        if ($run === null) {
            $this->error('Run '.$this->argument('run').' not found.');

            return self::FAILURE;
        }

        if ($run->status !== \App\Enums\PipelineStatus::Failed) {
            $this->error('Run '.$run->id.' is '.$run->status->value.' - only failed runs can be retried.');

            return self::FAILURE;
        }

        $from = $this->option('from');
        $allowed = ['generate_script', 'validate_script', 'submit_narration', 'await_narration', 'register_assets'];

        if ($from !== null && ! in_array($from, $allowed, true)) {
            $this->error('Invalid --from step. Allowed: '.implode(', ', $allowed));

            return self::FAILURE;
        }

        // A manual retry grants a fresh watchdog budget: the operator has
        // taken responsibility for this attempt, so automatic recovery must
        // still be available if it fails again.
        $run->forceFill(['auto_retry_count' => 0])->save();

        $step = PipelineOrchestrator::retryFromFailedStep($run, $from);

        $this->info('Run '.$run->id.' queued for retry from step "'.$step.'".');

        $this->dispatchStep($run, $step);

        return self::SUCCESS;
    }

    private function dispatchStep(PipelineRun $run, string $step): void
    {
        // Operator retry: force replaces the previous token so an older
        // in-flight job can no longer continue (it becomes a no-op).
        switch ($step) {
            case 'generate_script':
                PipelineDispatcher::generate($run->id, null, null, true);

                break;
            case 'validate_script':
                $script = $run->script()->first()
                    ?? $run->scripts()->first();

                if ($script !== null) {
                    PipelineDispatcher::validate($run->id, $script->id, null, true);
                } else {
                    PipelineDispatcher::generate($run->id, null, null, true);
                }

                break;
            case 'submit_narration':
                $script = $run->script()->first() ?? $run->scripts()->first();

                if ($script !== null) {
                    PipelineDispatcher::submitNarration($run->id, $script->id, null, true);
                }

                break;
            case 'await_narration':
                $submission = $run->submission()->first();

                if ($submission !== null) {
                    PipelineDispatcher::pollNarration($run->id, $submission->id, 0, null, true);
                } else {
                    $script = $run->script()->first() ?? $run->scripts()->first();

                    if ($script !== null) {
                        PipelineDispatcher::submitNarration($run->id, $script->id, null, true);
                    }
                }

                break;
            case 'register_assets':
                $submission = $run->submission()->first();

                if ($submission !== null) {
                    PipelineDispatcher::registerAssets($run->id, $submission->id, null, true);
                }

                break;
            default:
                PipelineDispatcher::generate($run->id, null, null, true);
        }
    }
}
