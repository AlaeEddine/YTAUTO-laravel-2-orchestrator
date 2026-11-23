<?php

namespace App\Jobs;

use App\Enums\PipelineStatus;
use App\Enums\ReviewStatus;
use App\Models\GeneratedScript;
use App\Models\PipelineEvent;
use App\Models\PipelineRun;
use App\Models\ProcessingSetting;
use App\Services\Editorial\ScriptValidator;
use App\Services\Pipeline\PipelineDispatcher;
use App\Services\Pipeline\PipelineOrchestrator;
use App\Support\ArabicTextNormalizer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Validation step: apply the editorial configuration's validation rules
 * to the generated script. On success, either wait for manual review
 * (when enabled) or submit to the narration module right away.
 */
class ValidateScriptJob implements ShouldQueue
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

    public function handle(): void
    {
        $run = PipelineRun::lockForUpdate()->find($this->runId);

        if ($run === null || ! $run->canDispatchStep()) {
            return;
        }

        if (! PipelineDispatcher::owns($run, $this->token)) {
            return;
        }

        if ($run->status !== PipelineStatus::ValidatingScript && $run->status !== PipelineStatus::GeneratingScript) {
            return;
        }

        $script = GeneratedScript::where('run_id', $run->id)->find($this->scriptId);

        if ($script === null) {
            PipelineOrchestrator::markFailed($run, 'validate_script', 'Generated script row not found (id '.$this->scriptId.').');

            return;
        }

        PipelineOrchestrator::markValidatingScript($run);

        $config = $run->editorialConfig
            ?? \App\Models\EditorialConfig::where('is_active', true)->where('is_default', true)->first();

        $rules = $config !== null ? $config->effectiveValidationRules() : \App\Models\EditorialConfig::defaultValidationRules();

        $record = \App\Support\SourceRecord::fromRun($run);
        $sourceText = implode("\n", [
            $record->field('title'),
            $record->field('company'),
            $record->field('location'),
            $record->field('contract_type'),
            $record->field('salary'),
            $record->field('description'),
            $record->field('requirements'),
            $record->field('benefits'),
        ]);

        $sections = $this->scriptSections($script->body);
        $title = (string) $script->title;

        // La génération normalise déjà la source et le script AR. Les runs
        // créés avant ce correctif (ou relancés depuis validate_script)
        // doivent subir EXACTEMENT la même normalisation, sinon la source
        // latine ("Fès") fait rejeter "فاس" à chaque passage et le run
        // rejoue l'LLM inutilement pendant des heures.
        if (str_starts_with(strtolower((string) $config->language), 'ar')) {
            $sourceText = ArabicTextNormalizer::normalize($sourceText);
            $normalized = array_map(
                static fn (string $text): string => ArabicTextNormalizer::normalize($text),
                $sections
            );
            $normalizedTitle = ArabicTextNormalizer::normalize($title);

            if ($normalized !== $sections || $normalizedTitle !== $title) {
                $sections = $normalized;
                $title = $normalizedTitle;

                // Persister le texte parlé : sinon la validation porterait
                // sur un texte propre alors que la narration garderait
                // l'ancien (cyrillique / nom de ville non canonique).
                $script->forceFill([
                    'body' => implode("\n\n", $sections),
                    'title' => $title,
                ])->save();
            }
        }

        $report = ScriptValidator::validate($sections, $rules, $sourceText, $title);

        $script->forceFill([
            'validation_report' => $report,
            'validated_at' => now(),
        ])->save();

        if (! $report['passed']) {
            $violations = $report['violations'] ?? [];
            $details = implode('; ', array_map(static fn ($v) => $v['detail'], $violations));

            // A validation failure is repairable data: send the script back
            // to the LLM with the exact violations so it corrects itself
            // before validation is attempted again. Bounded by
            // script_max_attempts: a stubborn rule cannot spin forever.
            $maxAttempts = max(1, (int) ProcessingSetting::current()->script_max_attempts);
            $attempts = (int) ($run->step_attempts ?? 0);

            if ($attempts < $maxAttempts) {
                PipelineEvent::log(
                    $run->id,
                    'validate_script',
                    'repair',
                    'Validation échouée ; renvoi au LLM pour correction ('.($attempts + 1).'/'.$maxAttempts.') : '.$details,
                    ['script_id' => $script->id, 'violations' => $violations],
                    'warning'
                );

                // Le repair ne part QUE de cette validation (token courant)
                // et seulement après la fin du job de génération précédent.
                PipelineOrchestrator::markGeneratingScript($run);
                PipelineDispatcher::generate($run->id, $violations, $this->token);

                return;
            }

            // No repair left: keep the script stored so an operator can edit
            // it in the dashboard and retry from this step.
            PipelineOrchestrator::markFailed($run, 'validate_script', 'Script failed validation: '.$details, ['script_id' => $script->id]);
            PipelineDispatcher::release($run, $this->token);

            return;
        }

        if (ProcessingSetting::current()->review_required) {
            PipelineOrchestrator::markAwaitingReview($run);
            PipelineDispatcher::release($run, $this->token);

            return;
        }

        // Review is disabled: a validated script is approved by definition.
        // Leaving it "pending" would mislead the dashboard (an approved and
        // already-narrated script showing as awaiting review).
        $script->forceFill(['review_status' => ReviewStatus::Approved])->save();

        PipelineDispatcher::submitNarration($run->id, $script->id, $this->token);
    }

    /** Split the stored body back into its three spoken sections. */
    private function scriptSections(string $body): array
    {
        $parts = array_map('trim', explode("\n\n", $body, 3));

        return [
            'introduction' => $parts[0] ?? '',
            'narration' => $parts[1] ?? '',
            'conclusion' => $parts[2] ?? '',
        ];
    }

    public function failed(\Throwable $e): void
    {
        $run = PipelineRun::find($this->runId);

        if ($run !== null) {
            PipelineOrchestrator::markFailed($run, 'validate_script', 'Job crashed: '.$e->getMessage());
            PipelineDispatcher::release($run, $this->token);
        }
    }
}
