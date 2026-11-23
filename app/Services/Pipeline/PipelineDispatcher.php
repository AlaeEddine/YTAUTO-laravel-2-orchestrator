<?php

namespace App\Services\Pipeline;

use App\Enums\PipelineStatus;
use App\Jobs\GenerateScriptJob;
use App\Jobs\PollNarrationJob;
use App\Jobs\RegisterAssetsJob;
use App\Jobs\SubmitNarrationJob;
use App\Jobs\ValidateScriptJob;
use App\Models\PipelineRun;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Single entry point for every L2 step dispatch.
 *
 * A run carries one `active_token`. It is replaced atomically (row lock)
 * when the next step is queued, and checked by the job on start. That gives
 * three guarantees the old scattered `::dispatch()` calls could not:
 *
 *  1. only ONE script/narration job can be in flight for a given run;
 *  2. a repair restarts only from the job that just finished (the previous
 *     token is required to hand over to the next step);
 *  3. watchdog / operator retries explicitly use $force, so they cannot be
 *     mistaken for an accidental duplicate.
 *
 * Jobs created before this service have a null token and remain valid
 * (owns() accepts them) so no in-flight work is lost on deployment.
 */
final class PipelineDispatcher
{
    public static function generate(
        int $runId,
        ?array $repairFeedback = null,
        ?string $expectedToken = null,
        bool $force = false
    ): bool {
        return self::issue(
            $runId,
            'generate_script',
            $expectedToken,
            $force,
            static fn (string $token) => GenerateScriptJob::dispatch($runId, null, $repairFeedback, $token)
        );
    }

    public static function validate(
        int $runId,
        int $scriptId,
        ?string $expectedToken = null,
        bool $force = false
    ): bool {
        return self::issue(
            $runId,
            'validate_script',
            $expectedToken,
            $force,
            static fn (string $token) => ValidateScriptJob::dispatch($runId, $scriptId, $token)
        );
    }

    public static function submitNarration(
        int $runId,
        int $scriptId,
        ?string $expectedToken = null,
        bool $force = false
    ): bool {
        return self::issue(
            $runId,
            'submit_narration',
            $expectedToken,
            $force,
            static fn (string $token) => SubmitNarrationJob::dispatch($runId, $scriptId, $token)
        );
    }

    public static function pollNarration(
        int $runId,
        int $submissionId,
        int $delaySeconds = 0,
        ?string $expectedToken = null,
        bool $force = false
    ): bool {
        return self::issue(
            $runId,
            'await_narration',
            $expectedToken,
            $force,
            static function (string $token) use ($runId, $submissionId, $delaySeconds) {
                $pending = PollNarrationJob::dispatch($runId, $submissionId, $token);

                if ($delaySeconds > 0) {
                    $pending->delay(now()->addSeconds($delaySeconds));
                }
            }
        );
    }

    public static function registerAssets(
        int $runId,
        int $submissionId,
        ?string $expectedToken = null,
        bool $force = false
    ): bool {
        return self::issue(
            $runId,
            'register_assets',
            $expectedToken,
            $force,
            static fn (string $token) => RegisterAssetsJob::dispatch($runId, $submissionId, $token)
        );
    }

    /** A job runs only if it still owns the run's single active token. */
    public static function owns(PipelineRun $run, ?string $token): bool
    {
        if ($token === null) {
            return true; // legacy job dispatched before the token existed
        }

        $current = $run->active_token;

        return $current !== null && hash_equals((string) $current, $token);
    }

    /** Free the token once the step reached a terminal outcome. */
    public static function release(PipelineRun $run, ?string $token = null): void
    {
        if (! self::owns($run, $token)) {
            return;
        }

        $run->forceFill(['active_token' => null, 'active_step' => null])->save();
    }

    private static function issue(
        int $runId,
        string $step,
        ?string $expectedToken,
        bool $force,
        Closure $makeJob
    ): bool {
        $token = DB::transaction(function () use ($runId, $step, $expectedToken, $force) {
            $run = PipelineRun::lockForUpdate()->find($runId);

            if ($run === null) {
                return null;
            }

            // A forced recovery (watchdog / operator) may issue a token even
            // from a terminal or review state: the caller has already moved
            // the run to the right step. Accidental duplicates stay blocked.
            if (! $force
                && ($run->status->isTerminal() || $run->status === PipelineStatus::AwaitingReview)) {
                return null;
            }

            $current = $run->active_token;

            if (! $force && $current !== null) {
                // A step may only hand over to the next one with its own
                // token. Every other caller is a duplicate: ignore it.
                if ($expectedToken === null || ! hash_equals((string) $current, $expectedToken)) {
                    return null;
                }
            }

            $token = Str::uuid()->toString();

            $run->forceFill([
                'active_token' => $token,
                'active_step' => $step,
                'step_updated_at' => now(),
            ])->save();

            return $token;
        });

        if ($token === null) {
            return false;
        }

        $makeJob($token);

        return true;
    }
}
