<?php

namespace App\Jobs;

use App\Enums\PipelineStatus;
use App\Enums\ReviewStatus;
use App\Models\EditorialConfig;
use App\Models\GeneratedScript;
use App\Models\LlmProvider;
use App\Models\PipelineRun;
use App\Services\Editorial\EditorialService;
use App\Services\L6\RecommendationIntakeService;
use App\Services\Llm\LlmException;
use App\Services\Pipeline\PipelineDispatcher;
use App\Services\Pipeline\PipelineOrchestrator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Editorial step: pick the applicable editorial configuration, generate
 * the full narration script through the configured LLM, store it with its
 * generation metadata. Job-offer logic lives in the TEMPLATE, never here.
 */
class GenerateScriptJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly int $runId,
        public readonly ?int $providerId = null,
        public readonly ?array $repairFeedback = null,
        public readonly ?string $token = null,
    ) {}

    public function handle(EditorialService $editorial, ?RecommendationIntakeService $l6Intake = null): void
    {
        $run = PipelineRun::lockForUpdate()->find($this->runId);

        if ($run === null || $run->status === PipelineStatus::Completed) {
            return; // stale job after a completed run - ignore
        }

        // A second generation for the same run (manual retry + watchdog +
        // repair) must never spend another LLM call. Only the job holding
        // the token issued by PipelineDispatcher is allowed to continue.
        if (! PipelineDispatcher::owns($run, $this->token)) {
            return;
        }

        if ($run->status !== PipelineStatus::GeneratingScript && $run->status !== PipelineStatus::Pending) {
            // Another worker already progressed this run.
            return;
        }

        if ($this->supersededBySelection($run)) {
            // Un seul run par chaîne et par jour : tout run resté en file
            // après le choix L4 (flood d'anciens scans) s'arrête ici.
            PipelineOrchestrator::markCancelled(
                $run,
                'generate_script',
                'Run annulé : une autre offre a été retenue pour cette chaîne ce jour (sélection quotidienne L4).'
            );

            return;
        }

        PipelineOrchestrator::markGeneratingScript($run);
        PipelineOrchestrator::startAttempt($run);

        // A run pinned to a config (language variant runs) must keep it.
        $config = $run->editorial_config_id !== null
            ? EditorialConfig::where('is_active', true)->find($run->editorial_config_id)
            : null;

        $config ??= $this->resolveEditorialConfig($run);

        if ($config === null) {
            PipelineOrchestrator::markFailed($run, 'generate_script', 'No active editorial configuration found (seed one or create it in the dashboard).');

            return;
        }

        $provider = app(\App\Services\Llm\LlmManager::class)->resolveProvider($this->providerId ?? $run->llm_provider_id);

        if ($provider === null) {
            PipelineOrchestrator::markFailed($run, 'generate_script', 'No LLM provider configured (add one in the dashboard -> LLM providers).');

            return;
        }

        $run->forceFill([
            'editorial_config_id' => $config->id,
            'llm_provider_id' => $provider->id,
        ])->save();

        // Queue delivery is at-least-once: a duplicate job must not spend
        // minutes on a second LLM call. Reuse a just-generated, validated
        // script; an older one means an operator asked for a fresh attempt.
        $existing = GeneratedScript::where('run_id', $run->id)->latest('id')->first();

        if ($existing !== null
            && ($existing->validation_report['passed'] ?? false) === true
            && $existing->created_at !== null
            && $existing->created_at->gt(now()->subMinutes(10))) {
            PipelineDispatcher::validate($run->id, $existing->id, $this->token);

            return;
        }

        $record = \App\Support\SourceRecord::fromRun($run);

        try {
            $result = $editorial->generate($record, $config, $provider, $this->repairFeedback);
        } catch (LlmException $e) {
            PipelineOrchestrator::markFailed($run, 'generate_script', 'LLM generation failed: '.$e->getMessage(), (array) $e->providerContext);
            PipelineDispatcher::release($run, $this->token);

            return;
        } catch (\Throwable $e) {
            PipelineOrchestrator::markFailed($run, 'generate_script', 'Unexpected generation failure: '.$e->getMessage());
            PipelineDispatcher::release($run, $this->token);

            return;
        }

        // Store the script + generation metadata (history row, never
        // overwrites prior attempts).
        $script = GeneratedScript::create([

            'run_id' => $run->id,
            'editorial_config_id' => $config->id,
            'llm_provider_id' => $provider->id,
            'language' => $result['language'],
            'title' => $result['title'] !== '' ? $result['title'] : 'Untitled',
            'body' => implode("\n\n", array_filter([
                $result['script']['introduction'] ?? '',
                $result['script']['narration'] ?? '',
                $result['script']['conclusion'] ?? '',
            ])),
            'output_format' => $result['output_format'],
            'estimated_duration_minutes' => $result['estimated_duration_minutes'],
            'generation_prompt' => $result['prompt'] ?? null,
            'generation_metadata' => $result['generation_metadata'],
            'validation_report' => $result['validation_report'],
            'review_status' => ReviewStatus::Pending,
        ]);

        // Traceabilite L6 -> script genere. L'echec du retour ne fait jamais
        // echec la generation : il est journalise dans les events L2.
        if ($l6Intake !== null) {
            try {
                $l6Intake->recordUsageFromResult(
                    $run->id,
                    $script->id,
                    $result['language'],
                    $result['generation_metadata']['l6_recommendations'] ?? []
                );
            } catch (\Throwable $e) {
                \App\Models\PipelineEvent::log(
                    $run->id,
                    'generate_script',
                    'warning',
                    'Retour L6 non enregistre : '.$e->getMessage(),
                    ['generated_script_id' => $script->id]
                );
            }
        }

        // Hand over only if we still own the run: a stale generation must
        // not queue a validation for a script nobody is waiting for.
        PipelineDispatcher::validate($run->id, $script->id, $this->token);
    }

    /**
     * Le run correspond-il à l'offre réellement choisie pour sa chaîne ce
     * jour ? Sans sélection enregistrée (mode historique), rien n'est
     * annulé — comportement inchangé.
     */
    private function supersededBySelection(PipelineRun $run): bool
    {
        // The continuous generator deliberately works through offers that
        // L4 did not pick today. L4 still decides what gets uploaded (2
        // videos / 24 h); this guard must only kill old scan floods, never
        // the engine keeping the next offer ready.
        if ($run->intake_mode === 'continuous') {
            return false;
        }

        if (! (bool) config('sources.selection.enabled', true)) {
            return false;
        }

        $table = (string) config('sources.selection.table', 'l4_daily_selections');

        if (! Schema::hasTable($table)) {
            return false;
        }

        $timezone = (string) config('sources.selection.timezone', 'Africa/Casablanca');
        $date = ($run->created_at ?? now())->timezone($timezone)->toDateString();
        $channel = $run->variant === 'ar' ? 'ar' : 'fr';

        $selected = DB::table($table)
            ->where('selection_date', $date)
            ->where('channel_code', $channel)
            ->whereIn('status', ['selected', 'consumed'])
            ->value('offer_id');

        if ($selected === null || (string) $selected === (string) $run->source_id) {
            return false;
        }

        // A run created today from a PAST selection is a deliberate catch-up
        // (generation is not capped by the daily upload cadence). Keep it if
        // that offer was ever selected for this channel; only real flood
        // leftovers - offers never selected - are cancelled.
        return ! DB::table($table)
            ->where('channel_code', $channel)
            ->where('offer_id', (string) $run->source_id)
            ->whereIn('status', ['selected', 'consumed'])
            ->exists();
    }

    /** Applicable config: active + matching category, else the default. */
    private function resolveEditorialConfig(PipelineRun $run): ?EditorialConfig
    {
        if ($run->category !== null && $run->category !== '') {
            $config = EditorialConfig::where('is_active', true)
                ->where('category', $run->category)
                ->orderByDesc('is_default')
                ->first();

            if ($config !== null) {
                return $config;
            }
        }

        return EditorialConfig::where('is_active', true)
            ->where('is_default', true)
            ->first();
    }

    public function failed(\Throwable $e): void
    {
        $run = PipelineRun::find($this->runId);

        if ($run !== null) {
            PipelineOrchestrator::markFailed($run, 'generate_script', 'Job crashed: '.$e->getMessage());
            PipelineDispatcher::release($run, $this->token);
        }
    }
}
