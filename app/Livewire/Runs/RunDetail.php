<?php

namespace App\Livewire\Runs;

use App\Enums\PipelineStatus;
use App\Enums\ReviewStatus;
use App\Jobs\PollNarrationJob;
use App\Jobs\RegisterAssetsJob;
use App\Jobs\SubmitNarrationJob;
use App\Jobs\ValidateScriptJob;
use App\Models\PipelineRun;
use App\Services\Pipeline\PipelineDispatcher;
use App\Services\Pipeline\PipelineOrchestrator;
use Livewire\Component;

class RunDetail extends Component
{
    public PipelineRun $run;

    /** Inline script editor state. */
    public string $scriptBody = '';
    public string $scriptTitle = '';
    public bool $editing = false;

    public function mount(PipelineRun $run): void
    {
        $this->run = $run->loadMissing(['script', 'submission', 'assets']);

        if ($this->run->script !== null) {
            $this->scriptBody = (string) $this->run->script->body;
            $this->scriptTitle = (string) $this->run->script->title;
        }
    }

    public function startEditing(): void
    {
        $this->editing = true;
    }

    public function cancelEditing(): void
    {
        $this->editing = false;

        if ($this->run->script !== null) {
            $this->scriptBody = (string) $this->run->script->body;
            $this->scriptTitle = (string) $this->run->script->title;
        }
    }

    /** Manual review / edit: save the script then (optionally) continue. */
    public function saveScript(): void
    {
        $script = $this->run->script()->first();

        if ($script === null) {
            session()->flash('error', 'No script to edit yet.');

            return;
        }

        $script->forceFill([
            'title' => $this->scriptTitle !== '' ? $this->scriptTitle : $script->title,
            'body' => $this->scriptBody,
            'edited_manually' => true,
            'review_status' => ReviewStatus::Approved,
            'reviewed_by' => 'dashboard',
            'reviewed_at' => now(),
        ])->save();

        $this->editing = false;

        session()->flash('status', 'Script saved.');
    }

    /** Approve (optionally edited) script and continue narration. */
    public function approveAndContinue(): void
    {
        $script = $this->run->script()->first();

        if ($script === null) {
            session()->flash('error', 'No script to approve.');

            return;
        }

        $script->forceFill([
            'review_status' => ReviewStatus::Approved,
            'reviewed_by' => 'dashboard',
            'reviewed_at' => now(),
        ])->save();

        $this->run->refresh();

        if ($this->run->status === PipelineStatus::AwaitingReview) {
            // SubmitNarrationJob refuses AwaitingReview (watchdog must not
            // touch a run waiting for a human): leave review first.
            \App\Services\Pipeline\PipelineOrchestrator::markSubmittingNarration($this->run);
            PipelineDispatcher::submitNarration($this->run->id, $script->id, null, true);
            session()->flash('status', 'Approved - narration submitted.');
        } else {
            session()->flash('status', 'Script approved.');
        }
    }

    /** Re-run validation on the (possibly edited) script. */
    public function revalidate(): void
    {
        $script = $this->run->script()->first();

        if ($script === null) {
            session()->flash('error', 'No script to validate.');

            return;
        }

        $this->run->forceFill([
            'status' => PipelineStatus::ValidatingScript,
            'step_attempts' => 0,
            'error_message' => null,
            'error_context' => null,
        ])->save();

        PipelineDispatcher::validate($this->run->id, $script->id, null, true);

        session()->flash('status', 'Validation dispatched.');
    }

    /** Retry a failed run from its failed step. */
    public function retry(): void
    {
        if ($this->run->status !== PipelineStatus::Failed) {
            session()->flash('error', 'Only failed runs can be retried.');

            return;
        }

        // Fresh watchdog budget after an explicit operator retry.
        $this->run->forceFill(['auto_retry_count' => 0])->save();

        $step = PipelineOrchestrator::retryFromFailedStep($this->run);

        switch ($step) {
            case 'generate_script':
                PipelineDispatcher::generate($this->run->id, null, null, true);

                break;
            case 'validate_script':
                $script = $this->run->script()->first() ?? $this->run->scripts()->first();
                $script !== null
                    ? PipelineDispatcher::validate($this->run->id, $script->id, null, true)
                    : PipelineDispatcher::generate($this->run->id, null, null, true);

                break;
            case 'submit_narration':
                $script = $this->run->script()->first() ?? $this->run->scripts()->first();
                $script !== null ? PipelineDispatcher::submitNarration($this->run->id, $script->id, null, true) : null;

                break;
            case 'await_narration':
                $submission = $this->run->submission()->first();
                $submission !== null ? PipelineDispatcher::pollNarration($this->run->id, $submission->id, 0, null, true) : null;

                break;
            case 'register_assets':
                $submission = $this->run->submission()->first();
                $submission !== null ? PipelineDispatcher::registerAssets($this->run->id, $submission->id, null, true) : null;

                break;
        }

        session()->flash('status', 'Retry dispatched for step "'.$step.'".');
    }

    /** Jump straight to asset registration (completed on the module side). */
    public function registerAssets(): void
    {
        $submission = $this->run->submission()->first();

        if ($submission === null) {
            session()->flash('error', 'No submission to register assets for.');

            return;
        }

        PipelineDispatcher::registerAssets($this->run->id, $submission->id, null, true);

        session()->flash('status', 'Asset registration dispatched.');
    }

    public function render(): \Illuminate\View\View
    {
        $this->run->load(['script', 'submission', 'assets', 'events']);

        return view('livewire.runs.detail', [
            'events' => $this->run->events()->limit(50)->get(),
        ]);
    }
}
