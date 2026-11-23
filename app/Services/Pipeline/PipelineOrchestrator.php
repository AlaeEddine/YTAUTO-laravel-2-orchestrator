<?php

namespace App\Services\Pipeline;

use App\Enums\PipelineStatus;
use App\Models\PipelineEvent;
use App\Models\PipelineRun;

/**
 * Single place for pipeline state transitions. Jobs call these helpers so
 * status changes, attempt counting and event logging always agree.
 *
 * Transitions (happy path):
 *   new -> generating_script -> validating_script -> (awaiting_review)
 *      -> submitting_narration -> generating_narration -> registering_assets
 *      -> completed
 *
 * Any step may fail: the run moves to `failed` with the error stored, and
 * a RETRY restarts from the failed step - completed work is never lost.
 */
class PipelineOrchestrator
{
    /* -------------------------------------------------- transitions */

    public static function markGeneratingScript(PipelineRun $run): void
    {
        self::transition($run, PipelineStatus::GeneratingScript, 'generate_script');
    }

    public static function markValidatingScript(PipelineRun $run): void
    {
        self::transition($run, PipelineStatus::ValidatingScript, 'validate_script');
    }

    public static function markAwaitingReview(PipelineRun $run): void
    {
        self::transition($run, PipelineStatus::AwaitingReview, 'review');
    }

    public static function markSubmittingNarration(PipelineRun $run): void
    {
        self::transition($run, PipelineStatus::SubmittingNarration, 'submit_narration');
    }

    public static function markGeneratingNarration(PipelineRun $run): void
    {
        self::transition($run, PipelineStatus::GeneratingNarration, 'await_narration');
    }

    public static function markRegisteringAssets(PipelineRun $run): void
    {
        self::transition($run, PipelineStatus::RegisteringAssets, 'register_assets');
    }

    public static function markCompleted(PipelineRun $run): void
    {
        self::transition($run, PipelineStatus::Completed, 'complete');
        $run->forceFill(['completed_at' => now()])->save();
        PipelineEvent::log($run->id, 'complete', 'completed', 'Pipeline completed for '.$run->sourceRef());
    }

    public static function markFailed(PipelineRun $run, string $step, string $message, array $context = []): void
    {
        $run->forceFill([
            'status' => PipelineStatus::Failed,
            'error_message' => mb_substr($message, 0, 4000),
            'error_context' => $context,
            'step_updated_at' => now(),
        ])->save();

        PipelineEvent::log($run->id, $step, 'failed', $message, $context, 'error');
    }

    /** Stop a run without treating it as an error (superseded by L4 selection). */
    public static function markCancelled(PipelineRun $run, string $step, string $message): void
    {
        $run->forceFill([
            'status' => PipelineStatus::Cancelled,
            'error_message' => mb_substr($message, 0, 4000),
            'step_updated_at' => now(),
            // A cancelled run is terminal: keeping its token would block the
            // single-flight gate and stall intake forever.
            'active_token' => null,
            'active_step' => null,
        ])->save();

        PipelineEvent::log($run->id, $step, 'cancelled', $message, [], 'warning');
    }

    /* -------------------------------------------------- internals */

    private static function transition(PipelineRun $run, PipelineStatus $status, string $step): void
    {
        $run->forceFill([
            'status' => $status,
            'current_step' => $step,
            'error_message' => null,
            'error_context' => null,
            'step_updated_at' => now(),
            'started_at' => $run->started_at ?? now(),
        ])->save();

        PipelineEvent::log($run->id, $step, $status->value, $status->label());
    }

    /** Bump the attempt counter for the current step. */
    public static function startAttempt(PipelineRun $run): void
    {
        $run->forceFill([
            'step_attempts' => $run->step_attempts + 1,
            'step_updated_at' => now(),
        ])->save();
    }

    /**
     * Retry entry point (dashboard / CLI): a failed run restarts from its
     * recorded step; step-level work already committed stays committed.
     */
    public static function retryFromFailedStep(PipelineRun $run, ?string $from = null): string
    {
        $allowed = ['generate_script', 'validate_script', 'submit_narration', 'await_narration', 'register_assets'];
        $step = $from !== null && in_array($from, $allowed, true)
            ? $from
            : ($run->current_step ?: 'generate_script');

        $target = match ($step) {
            'generate_script' => PipelineStatus::GeneratingScript,
            'validate_script', 'review' => PipelineStatus::ValidatingScript,
            'submit_narration' => PipelineStatus::SubmittingNarration,
            'await_narration' => PipelineStatus::GeneratingNarration,
            'register_assets' => PipelineStatus::RegisteringAssets,
            default => PipelineStatus::GeneratingScript,
        };

        $run->forceFill([
            'status' => $target,
            'step_attempts' => 0,
            'error_message' => null,
            'error_context' => null,
            'step_updated_at' => now(),
        ])->save();

        PipelineEvent::log($run->id, $step, 'retry', 'Retry requested for step '.$step);

        return $step;
    }
}
