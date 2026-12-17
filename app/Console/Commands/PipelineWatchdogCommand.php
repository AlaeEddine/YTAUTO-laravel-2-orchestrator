<?php

namespace App\Console\Commands;

use App\Enums\PipelineStatus;
use App\Models\PipelineEvent;
use App\Models\PipelineRun;
use App\Models\ProcessingSetting;
use App\Services\Pipeline\PipelineDispatcher;
use App\Services\Pipeline\PipelineOrchestrator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the chain moving without an operator. Three distinct cases:
 *
 *  1. busy run with no recent update  -> the worker died mid-step, requeue
 *     the SAME step (the token makes the dead job a no-op if it resurfaces);
 *  2. failed run                      -> repair the SAME run from its step;
 *  3. cancelled / awaiting-review     -> TERMINAL. Never restart that run.
 *     Move on to the NEXT run instead (a `new` run whose dispatch was lost).
 *
 * Every intervention spends one durable retry from the run. The former
 * "count retry events since updated_at" budget was broken: each step save
 * moved updated_at past the event, so the cap never applied.
 */
class PipelineWatchdogCommand extends Command
{
    protected $signature = 'pipeline:watchdog';

    protected $description = 'Requeue stalled steps, repair failed runs and advance past terminal runs';

    public function handle(): int
    {
        $stallMinutes = max(1, ProcessingSetting::current()->stall_minutes);
        $maxRetries = max(1, (int) config('pipeline.auto_retry_max', 5));
        $acted = 0;

        // 1. A busy run with no recent update is a crashed/interrupted step.
        foreach (PipelineRun::busy()
            ->where('step_updated_at', '<', now()->subMinutes($stallMinutes))
            ->get() as $run) {
            if (! $this->consumeBudget($run, $maxRetries)) {
                continue;
            }

            PipelineEvent::log(
                $run->id,
                $run->current_step ?? 'unknown',
                'requeued',
                'Watchdog requeued stalled step (no update for '.$stallMinutes.' minutes).',
                [],
                'warning'
            );

            $this->info('Requeuing run '.$run->id.' (step '.$run->current_step.', stalled).');

            $fresh = $run->fresh();
            $fresh->forceFill(['step_attempts' => 0, 'step_updated_at' => now()])->save();
            $this->redispatch($fresh, (string) $fresh->current_step);
            $acted++;
        }

        // 2. A failed run is recoverable: repair the SAME run. The budget
        //    is durable, so a permanently broken offer stops cleanly.
        foreach (PipelineRun::where('status', PipelineStatus::Failed)
            ->where('updated_at', '<', now()->subMinutes(2))
            ->get() as $run) {
            if (! $this->consumeBudget($run, $maxRetries)) {
                continue;
            }

            $step = (string) $run->current_step;

            // A failed narration must be SUBMITTED again: L3 requeues its
            // failed job on re-submission. Re-polling the dead submission
            // would only fail again. A failed validation needs a fresh
            // script, not the same rejected text.
            $from = match ($step) {
                'await_narration' => 'submit_narration',
                'validate_script', 'review' => 'generate_script',
                default => $step !== '' ? $step : 'generate_script',
            };

            $fresh = $run->fresh();
            PipelineOrchestrator::retryFromFailedStep($fresh, $from);

            $this->info('Auto-recovering run '.$fresh->id.' (failed) from step "'.$from.'".');

            $this->redispatch($fresh, $from);
            $acted++;
        }

        // 3. cancelled / awaiting_review are terminal: NEVER re-dispatch
        //    them. Advance the chain by starting pending runs that have no
        //    generation job yet (scan dispatched them at creation; a lost
        //    job leaves the run `new` with no token forever).
        $acted += $this->dispatchPending($stallMinutes);

        if ($acted === 0) {
            $this->line('No stalled, failed or pending runs to advance.');
        }

        return self::SUCCESS;
    }

    /**
     * Spend one retry from the run's durable budget inside a row lock so two
     * overlapping watchdog processes cannot recover the same run twice.
     */
    private function consumeBudget(PipelineRun $run, int $maxRetries): bool
    {
        return DB::transaction(function () use ($run, $maxRetries) {
            $locked = PipelineRun::lockForUpdate()->find($run->id);

            if ($locked === null) {
                return false;
            }

            $used = (int) $locked->auto_retry_count;

            if ($used >= $maxRetries) {
                // Log once per exhausted budget, not on every 5-minute
                // watchdog tick. A later manual retry logs a new `retry`
                // event, so a fresh exhaustion is logged again.
                $lastStatus = PipelineEvent::where('run_id', $locked->id)
                    ->orderByDesc('id')
                    ->value('status');

                if ($lastStatus !== 'retry_exhausted') {
                    PipelineEvent::log(
                        $locked->id,
                        $locked->current_step ?? 'unknown',
                        'retry_exhausted',
                        'Watchdog retry budget exhausted ('.$used.'/'.$maxRetries.'): manual intervention required.',
                        [],
                        'warning'
                    );
                }

                // Un run bloqué qui a épuisé son budget ne doit pas rester
                // « en vol » pour toujours : il bloquait l'intake un-à-un
                // (`submitting_narration` figé depuis 3 jours = plus aucune
                // nouvelle offre générée). On le clôt proprement en échec,
                // il devient terminal et le scan suivant repart.
                if ($locked->status !== PipelineStatus::Failed
                    && in_array($locked->status->value, PipelineStatus::busyStatuses(), true)) {
                    $locked->forceFill([
                        'status' => PipelineStatus::Failed,
                        'error_message' => 'Watchdog: budget de reprise épuisé à l\'étape "'
                            .($locked->current_step ?? 'unknown').'".',
                    ])->save();
                }

                return false;
            }

            $locked->forceFill(['auto_retry_count' => $used + 1])->save();

            return true;
        });
    }

    /**
     * Start the NEXT run(s): `new` runs with no live generation job. A stale
     * token older than the stall window means the queued job was lost; a
     * forced fresh token makes that old job a no-op if it resurfaces.
     */
    private function dispatchPending(int $stallMinutes): int
    {
        $started = 0;

        $pending = PipelineRun::where('status', PipelineStatus::Pending)
            ->where('created_at', '<', now()->subMinutes(2))
            ->get();

        foreach ($pending as $run) {
            $staleToken = $run->active_token !== null
                && $run->step_updated_at !== null
                && $run->step_updated_at->lt(now()->subMinutes($stallMinutes));

            if ($run->active_token !== null && ! $staleToken) {
                continue; // generation job is already in flight
            }

            if (! PipelineDispatcher::generate($run->id, null, null, $staleToken)) {
                continue;
            }

            PipelineEvent::log(
                $run->id,
                'generate_script',
                'requeued',
                $staleToken
                    ? 'Watchdog replaced a lost generation job (stale token).'
                    : 'Watchdog started pending run (no generation job).',
                [],
                'warning'
            );

            $this->info('Advancing to run '.$run->id.' (was new, no live generation job).');
            $started++;
        }

        return $started;
    }

    /**
     * Re-dispatch the exact step a run needs. $force is explicit recovery:
     * the stale token is replaced atomically, so an older duplicate no-ops.
     */
    private function redispatch(PipelineRun $run, string $step): void
    {
        switch ($step) {
            case 'generate_script':
                PipelineDispatcher::generate($run->id, null, null, true);

                break;
            case 'validate_script':
                $script = $run->script()->first() ?? $run->scripts()->first();
                $script !== null
                    ? PipelineDispatcher::validate($run->id, $script->id, null, true)
                    : PipelineDispatcher::generate($run->id, null, null, true);

                break;
            case 'submit_narration':
                $script = $run->script()->first() ?? $run->scripts()->first();

                if ($script !== null) {
                    PipelineDispatcher::submitNarration($run->id, $script->id, null, true);
                }

                break;
            case 'await_narration':
                $submission = $run->submission()->first();

                if ($submission !== null && $submission->external_id !== null) {
                    PipelineDispatcher::pollNarration($run->id, $submission->id, 0, null, true);
                } elseif (($script = $run->script()->first() ?? $run->scripts()->first()) !== null) {
                    PipelineDispatcher::submitNarration($run->id, $script->id, null, true);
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
