<?php

namespace App\Services\Editorial;

use App\Models\EditorialConfig;
use App\Models\LlmProvider;
use App\Services\L6\RecommendationIntakeService;
use App\Services\Llm\LlmException;
use App\Services\Llm\LlmManager;
use App\Services\Llm\StructuredOutput;
use App\Support\ArabicTextNormalizer;
use App\Support\SourceRecord;

/**
 * High-level editorial generation: template -> prompt -> LLM structured
 * output -> validated script. One bounded regeneration round on
 * validation failure, with the validator's feedback appended to the
 * prompt (config: llm.json_repair_max_attempts / editorial rules).
 */
class EditorialService
{
    public function __construct(
        private readonly TemplateLoader $templates,
        private readonly PromptComposer $composer,
        private readonly LlmManager $llm,
        private readonly ScriptAuditor $auditor,
        private readonly ?RecommendationIntakeService $l6Intake = null,
    ) {}

    /**
     * @return array{
     *   script: array{introduction: string, narration: string, conclusion: string},
     *   title: string, language: string, output_format: string,
     *   estimated_duration_minutes: float|null,
     *   generation_metadata: array, validation_report: array
     * }
     * @throws LlmException when the LLM fails or output stays unusable.
     */
    public function generate(SourceRecord $record, EditorialConfig $config, LlmProvider $provider, ?array $feedback = null): array
    {
        $template = $this->templates->load($config);
        $prompt = $this->composer->compose($template, $record, $config);
        $rules = $config->effectiveValidationRules();
        $auditEnabled = (bool) config('editorial.audit.enabled', true);

        // L6 recommendations are ADVISORY prompt directives only. They are
        // appended BEFORE the hard source/validator guards below, so a
        // recommendation can never override a fact or a template rule.
        $l6Used = [];
        if ($this->l6Intake !== null) {
            $l6 = $this->l6Intake->directivesFor($config);
            if ($l6['directives'] !== []) {
                $prompt .= "\n\n== L6 ACCEPTED RECOMMENDATIONS (ADVISORY ONLY) ==\n"
                    .implode("\n", array_map(static fn (string $d): string => '- '.$d, $l6['directives']))
                    ."\nNever break the source facts or the hard validation rules above.";
                $l6Used = $l6['recommendations'];
            }
        }

        // The template asks for a salary hook. When the offer states no
        // salary, that hook makes the small model invent an amount, which
        // the "forbidden unless in source" rule rejects. Override it.
        if (trim((string) $record->field('salary')) === '') {
            $prompt .= "\n\n== THIS OFFER STATES NO SALARY ==\n"
                ."Never mention a salary, a pay amount, dirhams, MAD or DH anywhere (title included). "
                ."Hook on the opportunity itself instead: the role, the company and why it matters.";
        }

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

        $isArabic = str_starts_with(strtolower((string) $config->language), 'ar');

        if ($isArabic) {
            // The record spells places in Latin. Canonicalize both sides so
            // the "forbidden unless in source" city rules compare like with
            // like, and ask the model to look up the Arabic correspondence
            // instead of transliterating a Latin name into Arabic letters.
            $sourceText = ArabicTextNormalizer::normalize($sourceText);
            $prompt .= "\n\n== ARABIC PLACE NAMES ==\n"
                ."Écris chaque nom de ville ou de lieu avec sa forme arabe canonique : cherche la correspondance "
                ."(Casablanca => الدار البيضاء, Rabat => الرباط, Khenifra => خنيفرا). "
                ."Ne translittère jamais un nom latin en lettres arabes (pas de كازبلكا) "
                ."et n'écris aucune lettre cyrillique (а, р, ф...). Aucun harakat/tachkil.";
        }

        if ($feedback !== null && $feedback !== []) {
            $lines = array_map(
                static fn ($v): string => is_array($v) ? (string) ($v['detail'] ?? '') : (string) $v,
                $feedback
            );
            $lines = array_values(array_filter($lines, static fn (string $l): bool => $l !== ''));

            if ($lines !== []) {
                $prompt .= "\n\n== CORRECTIONS FROM THE PREVIOUS VALIDATION ==\n"
                    .implode("\n", array_map(static fn (string $l): string => '- '.$l, $lines))
                    ."\nCorrige tous ces points dans la réponse complète, sans changer les faits de la fiche source.";
            }
        }

        $maxRounds = 1 + max(0, (int) config('llm.json_repair_max_attempts', 1));
        $messages = [['role' => 'user', 'content' => $prompt]];

        // Small models often produce their best script in round 1 and a
        // shorter, degraded one after a repair instruction. Keep the
        // attempt with the fewest violations; on a tie keep the longest.
        $best = null;
        $bestScore = PHP_INT_MAX;
        $bestWords = -1;
        $rounds = [];

        for ($round = 1; $round <= $maxRounds; $round++) {
            $response = $this->llm->complete($provider, $messages, true);

            $data = StructuredOutput::parseObject($response->content);

            $replacements = (array) ($rules['transliteration_replacements'] ?? []);

            // The script is spoken unvocalized Darija: dropping harakat
            // here also lets the replacement map match vocalized names.
            $script = [
                'introduction' => self::stripArabicMarks(trim((string) ($data['script']['introduction'] ?? ''))),
                'narration' => self::stripArabicMarks(trim((string) ($data['script']['narration'] ?? ''))),
                'conclusion' => self::stripArabicMarks(trim((string) ($data['script']['conclusion'] ?? ''))),
            ];

            if ($isArabic) {
                // Cyrillic look-alikes and transliterated place names are
                // repaired before the validator ever sees the text. The
                // legacy map rewrites Arabic names to Latin: skip it here.
                $script = array_map(
                    static fn (string $text): string => ArabicTextNormalizer::normalize($text),
                    $script
                );
            } elseif ($replacements !== []) {
                $script = array_map(
                    static fn (string $text): string => self::replaceTransliterations($text, $replacements),
                    $script
                );
            }

            $title = self::stripArabicMarks(trim((string) ($data['title'] ?? $record->field('title'))));

            if ($isArabic) {
                $title = ArabicTextNormalizer::normalize($title);
            } elseif ($replacements !== []) {
                $title = self::replaceTransliterations($title, $replacements);
            }

            $validation = ScriptValidator::validate($script, $rules, $sourceText, $title);

            // The model reliably writes a good body but often drops the
            // salary when it rewrites the title. The source record already
            // states it: splice it in instead of burning a whole repair
            // round (or failing the run) over a title string.
            if (! $validation['passed'] && self::onlyTitleSalaryViolation($validation)) {
                $patchedTitle = self::withSalaryInTitle($title, (string) $record->field('salary'), $isArabic);
                // Ne jamais forcer `passed = true` : le titre patché doit
                // repasser le validateur, sinon on publie un titre toujours
                // invalide avec un rapport qui affirme le contraire.
                $revalidated = ScriptValidator::validate($script, $rules, $sourceText, $patchedTitle);

                if ($revalidated['passed']) {
                    $title = $patchedTitle;
                    $validation = $revalidated;
                }
            }

            $audit = null;

            if ($auditEnabled) {
                try {
                    $audit = $this->auditor->audit($script, $record, $config);
                } catch (\Throwable) {
                    // The audit can only improve a script, never block it.
                    $audit = null;
                }
            }

            $metadata = [
                'driver' => $response->metadata,
                'round' => $round,
                'prompt_chars' => strlen($prompt),
                'structured_keys' => array_keys($data),
                'l6_recommendations' => $l6Used,
            ];

            $auditPenalty = $audit === null ? 0 : count($audit['violations']);
            $score = count($validation['violations'] ?? []) * 100 + $auditPenalty;
            $roundWords = (int) ($validation['word_count'] ?? 0);

            $rounds[] = [
                'round' => $round,
                'words' => $roundWords,
                'violations' => array_column($validation['violations'] ?? [], 'detail'),
                'audit' => $audit === null ? null : array_column($audit['violations'], 'detail'),
            ];

            if ($best === null || $score < $bestScore || ($score === $bestScore && $roundWords > $bestWords)) {
                $best = compact('script', 'title', 'data', 'validation', 'metadata', 'audit');
                $bestScore = $score;
                $bestWords = $roundWords;
            }

            if ($validation['passed'] && ($audit === null || $audit['passed'])) {
                break;
            }

            $feedback = array_map(static fn ($v) => '- '.$v['detail'], $validation['violations'] ?? []);

            if ($audit !== null && ! $audit['passed']) {
                $feedback = array_merge($feedback, array_map(static fn ($v) => '- '.$v['detail'], $audit['violations']));
            }

            // Rebuild a clean conversation for the repair round. Appending
            // the invalid answer makes the small local model imitate its
            // own broken structure (English title, missing movements)
            // and drift further with each round.
            $messages = [['role' => 'user', 'content' =>
                $prompt
                ."\n\n== CORRECTIONS REQUIRED (previous answer violated these rules) ==\n"
                .implode("\n", $feedback)
                ."\n".$this->repairGuidance($validation, $rules, $record, $isArabic)
                .($audit !== null && ! $audit['passed'] ? "\n".$audit['guidance'] : '')
                ."\nWrite the complete JSON object again, following every instruction of the prompt above, everything else unchanged."]];
        }

        // All rounds failed validation: keep the round with the fewest
        // violations (the last one is often the most degraded), store it
        // and stop with an explicit error.
        $best ??= compact('script', 'title', 'data', 'validation', 'metadata') + ['audit' => null];

        // Habibi TTS MAR speaks unvocalised Darija: never add harakat,
        // even on the degraded fallback path. Strip any that the model
        // may have produced so the spoken script and the title stay plain.
        if ($isArabic) {
            $best['script'] = array_map(
                static fn (string $text): string => ArabicTextNormalizer::normalize(self::stripArabicMarks($text)),
                $best['script']
            );
            $best['title'] = ArabicTextNormalizer::normalize(self::stripArabicMarks($best['title']));
        }

        return [
            'script' => $best['script'],
            'title' => mb_substr($best['title'], 0, 120),
            'language' => (string) ($best['data']['language'] ?? $config->language),
            'output_format' => (string) ($best['data']['output_format'] ?? $config->video_format),
            'estimated_duration_minutes' => isset($best['data']['estimated_duration_minutes']) && is_numeric($best['data']['estimated_duration_minutes'])
                ? (float) $best['data']['estimated_duration_minutes']
                : null,
            'prompt' => $prompt,
            'generation_metadata' => $best['metadata'] + ['rounds' => $rounds],
            'validation_report' => $best['validation'] + ['audit' => $best['audit'] ?? null],
        ];
    }

    /**
     * True when the only violation is the missing salary in the title.
     */
    private static function onlyTitleSalaryViolation(array $validation): bool
    {
        $violations = $validation['violations'] ?? [];

        if ($violations === []) {
            return false;
        }

        foreach ($violations as $violation) {
            $detail = (string) ($violation['detail'] ?? '');

            $hasTitle = preg_match('/(title|titre|العنوان)/iu', $detail) === 1;
            $hasSalary = preg_match('/(salary|salaire|rémunération|راتب|أجر)/iu', $detail) === 1;

            if (! $hasTitle || ! $hasSalary) {
                return false;
            }
        }

        return true;
    }

    /** Append the record's own salary to the title (never invents one). */
    private static function withSalaryInTitle(string $title, string $salary, bool $arabic = false): string
    {
        $salary = trim(preg_replace('/\s+/u', ' ', $salary) ?? $salary);

        if ($salary === '') {
            return $title;
        }

        // Un titre FR ne doit jamais recevoir un suffixe arabe.
        $suffix = $arabic ? ' راتب: '.$salary : ' - Salaire : '.$salary;
        $room = max(20, 115 - mb_strlen($suffix));

        return mb_substr($title !== '' ? $title : ($arabic ? 'عرض شغل' : 'Offre d emploi'), 0, $room).$suffix;
    }

    /**
     * Remove Arabic diacritics so names are matched and spoken plainly.
     */
    private static function stripArabicMarks(string $text): string
    {
        return preg_replace('/[\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}]/u', '', $text) ?? $text;
    }

    /**
     * Rewrite Arabic spellings of record names to their exact Latin form.
     * Glued Darija prepositions are dropped, since the sentence already
     * carries its own preposition (في الرباط, نزلين للدار البيضاء).
     *
     * @param  array<string, string>  $map  Arabic variant => Latin name
     */
    private static function replaceTransliterations(string $text, array $map): string    {
        uksort($map, static fn ($a, $b) => mb_strlen((string) $b) <=> mb_strlen((string) $a));

        foreach ($map as $arabic => $latin) {
            $arabic = (string) $arabic;
            $latin = (string) $latin;

            if ($arabic === '' || $latin === '') {
                continue;
            }

            $pattern = '/(?:(?:[وفبك]|ال|[وفبك]ال|لل))?'.preg_quote($arabic, '/').'/u';

            $text = preg_replace($pattern, $latin, $text) ?? $text;
        }

        return $text;
    }

    /**
     * Concrete, actionable repair instructions: small local models tend to
     * ignore a bare "minimum words" violation, so state the deficit and
     * where to expand, and forbid rephrasing unsupported claims.
     */
    private function repairGuidance(array $validation, array $rules, ?SourceRecord $record = null, bool $isArabic = false): string
    {
        $lines = [];

        foreach ($validation['violations'] ?? [] as $violation) {
            if (($violation['rule'] ?? '') === 'min_words') {
                $min = (int) ($rules['min_words'] ?? 0);
                $words = (int) ($validation['word_count'] ?? 0);
                $need = max(1, $min - $words);
                $lines[] = "Add at least {$need} more spoken words (current total {$words}, required minimum {$min}). "
                    .'Expand the narration body movement by movement: the offer, what the employer really looks for, the tips specific to this job title, the application file, how to apply without mistakes, the interview method, then the disqualifying errors and the 48-hour plan. '
                    .'The job-specific movement must name a concrete gesture, tool, document or phrase usable tomorrow, tied to the title and the requirements of the record. '
                    .'Give every piece of advice its own complete sentence - do not merge ideas into one long sentence. '
                    .'Keep the introduction and conclusion short.';
            }
            $detail = (string) ($violation['detail'] ?? '');
            $rule = (string) ($violation['rule'] ?? '');

            if (in_array($rule, ['forbidden_patterns', 'forbidden_unless_in_source'], true)
                && ! str_contains($detail, 'Cyrillic')
                && ! str_contains($detail, 'transliterated')) {
                $lines[] = 'Delete the flagged claims completely; do not paraphrase them and do not replace them with synonyms.';
            }
            if (str_contains($detail, 'Cyrillic')) {
                $lines[] = 'Remplace immédiatement chaque lettre cyrillique par la lettre arabe correspondante '
                    .'(а => ا, р => ر, ф => ف) : « فيخنيfra » doit devenir « في خنيفرا ». '
                    .'Ne laisse aucune lettre cyrillique dans le titre ni dans le script.';
            }
            if (str_contains($detail, 'transliterated')) {
                if ($isArabic) {
                    $lines[] = 'Cherche la correspondance arabe canonique du nom de lieu et écris-la exactement '
                        .'(Casablanca => الدار البيضاء, pas كازبلكا). '
                        .'Garde toutes les autres phrases, la longueur et la structure inchangées.';
                } else {
                    $names = $record !== null
                        ? array_values(array_filter([(string) $record->field('company'), (string) $record->field('location')]))
                        : [];

                    $lines[] = 'Write the company and place names with the exact Latin spelling of the record'
                        .($names !== [] ? ' ('.implode(', ', $names).')' : '')
                        .' in the title and in every sentence: Arabic letters are not allowed for these names. '
                        .'Only swap the spelling of the name: keep every other sentence, the length and the structure unchanged, and never delete content.';
                }
            }
            if (str_contains((string) ($violation['detail'] ?? ''), 'meta commentary')) {
                $lines[] = 'Never mention the source record itself. If a detail (contract, salary) is absent, silently omit it instead of saying it is missing.';
            }
            if (($violation['rule'] ?? '') === 'required_facts') {
                $detail = (string) ($violation['detail'] ?? '');
                $lines[] = 'Keep this mandatory source fact and state it plainly in one spoken sentence: '.$detail.'.';
                if (str_contains($detail, 'first sentence')) {
                    $lines[] = 'Move the salary sentence to the very start of the introduction: it must be the FIRST sentence, before the position, the city and the company.';
                }
                if (str_contains($detail, 'title')) {
                    $lines[] = 'Put the salary exactly as the record gives it inside the title as well.';
                }
            }
        }

        return implode("\n", array_unique($lines));
    }

    /**
     * The pipeline treats a failed validation as a step failure: the run
     * records the stored script and a validation error, and the script
     * can be edited manually from the dashboard then resumed.
     */
    public function validationPassed(array $result): bool
    {
        return (bool) ($result['validation_report']['passed'] ?? false);
    }
}
