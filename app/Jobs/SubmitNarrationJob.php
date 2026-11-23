<?php

namespace App\Jobs;

use App\Enums\NarrationPhase;
use App\Enums\PipelineStatus;
use App\Models\PipelineEvent;
use App\Models\PipelineRun;
use App\Services\Pipeline\PipelineDispatcher;
use App\Services\Pipeline\PipelineOrchestrator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Submit the approved script to the Livliv narration module (its real
 * HTTP interface, configured in config/narration.php). The module owns
 * LLM text -> local TTS -> playback -> lip sync; we never reimplement
 * any of that. On an accepted submission, polling takes over.
 */
class SubmitNarrationJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly int $runId,
        public readonly int $scriptId,
        public readonly ?string $token = null,
    ) {}

    public function handle(\App\Contracts\NarrationGateway $gateway): void
    {
        $run = PipelineRun::lockForUpdate()->find($this->runId);

        if ($run === null || ! $run->canDispatchStep()) {
            return;
        }

        if (! PipelineDispatcher::owns($run, $this->token)) {
            return;
        }

        if ($run->status !== PipelineStatus::SubmittingNarration
            && $run->status !== PipelineStatus::ValidatingScript
            && $run->status !== PipelineStatus::AwaitingReview) {
            return;
        }

        $script = \App\Models\GeneratedScript::where('run_id', $run->id)->find($this->scriptId);

        if ($script === null) {
            PipelineOrchestrator::markFailed($run, 'submit_narration', 'Script not found (id '.$this->scriptId.').');

            return;
        }

        PipelineOrchestrator::markSubmittingNarration($run);
        PipelineOrchestrator::startAttempt($run);

        // Duplicate-submission guard: an in-flight submission for this run
        // means an earlier submit already succeeded - resume polling it.
        $existing = $run->submission()->first();

        if ($existing !== null && $existing->external_id !== null && $existing->inFlight()) {
            PipelineEvent::log($run->id, 'submit_narration', 'skipped', 'Submission already in flight ('.$existing->external_id.'), resuming polling.');

            PipelineDispatcher::pollNarration($run->id, $existing->id, 0, $this->token);

            return;
        }

        $config = $run->editorialConfig;
        $record = \App\Support\SourceRecord::fromRun($run);
        // Per-config studio selection wins over the global narration config;
        // an absent/blank key falls back so older configs behave exactly as
        // before (payload v2 stays retrocompatible with v1 callers).
        $studio = is_array($config?->studio_options ?? null) ? $config->studio_options : [];
        $pick = static function (string $key, string $fallback) use ($studio): string {
            $value = trim((string) ($studio[$key] ?? ''));

            return $value !== '' ? $value : $fallback;
        };
        $videoEngine = $pick('video_engine', (string) config('narration.video_engine', ''));
        $videoFormat = $pick('format', (string) config('narration.video_format', ''));
        $ttsEngine = $pick('tts', (string) config('narration.tts', ''));
        $profile = $pick('creative_profile', (string) config('narration.creative_profile', ''));
        $language = $pick('language', (string) ($config->narration_language ?? config('narration.language', 'fr-FR')));
        $voice = $pick('voice', (string) ($config->narration_voice ?? config('narration.voice', '')));

        // Same guard as L3: a stale config or an older draft must never send
        // the TTS reference phrase downstream. Old AR voice ids resolve to
        // the clean short reference (arab1_ref).
        $body = preg_replace(
            '/\s*خذ\s*وقتك\s*[،,؛]?\s*فأنا\s*بجانبك\s*دائما\s*[.؟!]?\s*/u',
            ' ',
            (string) $script->body
        ) ?? (string) $script->body;
        $body = trim(preg_replace('/[ \t]{2,}/u', ' ', $body) ?? $body);

        if (str_starts_with(strtolower($language), 'ar')
            && in_array(strtolower($voice), ['arab1', 'arab2', 'male_mar'], true)) {
            $voice = 'arab1_ref';
        }

        $studioExtras = array_filter([
            'target_duration' => trim((string) ($studio['duration_seconds'] ?? '')),
            'pronunciation_profile' => trim((string) ($studio['pronunciation_profile'] ?? '')),
            'identity' => trim((string) ($studio['identity'] ?? '')),
            'composition_template' => trim((string) ($studio['composition_template'] ?? '')),
        ], static fn (string $value): bool => $value !== '');

        try {
            $externalId = $gateway->submit(
                script: $body,
                language: $language,
                voice: $voice !== '' ? $voice : null,
                meta: array_merge([
                    'title' => $script->title,
                    // Variant keeps FR/AR distinct in L3; the content fingerprint
                    // lets a regenerated script create a new job instead of
                    // being deduped onto the previous untouched narration.
                    'source_ref' => $run->variantRef().':'.substr(sha1($body), 0, 10)
                        .':'.($videoEngine !== '' ? $videoEngine : 'default')
                        .':'.($videoFormat !== '' ? $videoFormat : 'default')
                        .':'.($ttsEngine !== '' ? $ttsEngine : 'default'),
                    'variant' => $run->variant ?: 'fr',
                    // Traçabilité de l'offre jusqu'aux analytics L4 : permet
                    // d'apprendre quelles catégories/villes/contrats font des vues.
                    'offer_id' => (string) $run->source_id,
                    'offer_table' => (string) $run->source_table,
                    'offer_category' => $record->field('category') !== '' ? $record->field('category') : (string) ($run->category ?? ''),
                    'offer_location' => $record->field('location'),
                    'offer_contract' => $record->field('contract_type'),
                    'offer_salary' => $record->field('salary'),
                    'company' => $record->field('company'),
                    'location' => $record->field('location'),
                    'contract_type' => $record->field('contract_type'),
                    'salary' => $record->field('salary'),
                    // The offer link lets L3 fetch the company's real logo and
                    // derive the video palette from it, instead of inventing a
                    // mark. Empty when the source record has no URL.
                    'offer_url' => $record->field('url'),
                    // Spoken paragraphs, so the video can show synced captions
                    // while the avatar narrates (offer, job, qualities, tips).
                    'sections' => array_values(array_filter(array_map(
                        'trim',
                        preg_split('/\R\s*\R/u', $body) ?: []
                    ))),
                    'avatar' => (string) config('narration.avatar', ''),
                    'tts' => $ttsEngine,
                    'video_engine' => $videoEngine,
                    'format' => $videoFormat,
                    'profile' => $profile,
                    'payload_version' => (string) config('narration.payload_version', '2'),
                ], $studioExtras),
            );
        } catch (\App\Integration\Exceptions\NarrationIntegrationException $e) {
            PipelineOrchestrator::markFailed($run, 'submit_narration', $e->getMessage(), ['script_id' => $script->id]);
            PipelineDispatcher::release($run, $this->token);

            return;
        } catch (\Throwable $e) {
            PipelineOrchestrator::markFailed($run, 'submit_narration', 'Unexpected submit failure: '.$e->getMessage(), ['script_id' => $script->id]);
            PipelineDispatcher::release($run, $this->token);

            return;
        }

        $submission = \App\Models\NarrationSubmission::firstOrCreate(
            [
                'run_id' => $run->id,
                'external_id' => $externalId,
            ],
            [
                'script_id' => $script->id,
                'language' => $language,
                'voice' => $voice !== '' ? $voice : null,
                'phase' => NarrationPhase::Pending,
                'submitted_at' => now(),
                'poll_started_at' => now(),
            ]
        );

        PipelineEvent::log($run->id, 'submit_narration', 'submitted', 'Narration job '.$externalId.' accepted by the narration module.');

        PipelineOrchestrator::markGeneratingNarration($run);

        PipelineDispatcher::pollNarration($run->id, $submission->id, 0, $this->token);
    }

    public function failed(\Throwable $e): void
    {
        $run = PipelineRun::find($this->runId);

        if ($run !== null) {
            PipelineOrchestrator::markFailed($run, 'submit_narration', 'Job crashed: '.$e->getMessage());
            PipelineDispatcher::release($run, $this->token);
        }
    }
}
