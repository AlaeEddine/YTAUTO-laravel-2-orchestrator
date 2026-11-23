<?php

namespace App\Services\Editorial;

use App\Models\EditorialConfig;
use App\Support\SourceRecord;

/**
 * Second, non-LLM opinion on a generated script: is the advice actually
 * tied to this trade, and does it claim requirements the record never
 * states? Violations here are soft - they feed one targeted repair round
 * and never fail a run that already passed the hard validator.
 */
class ScriptAuditor
{
    /** Words too generic to prove that advice is trade-specific. */
    private const STOPWORDS = [
        'offre', 'poste', 'emploi', 'travail', 'travaux', 'entreprise', 'societe',
        'recrute', 'recrutement', 'recherche', 'candidat', 'candidate', 'candidature',
        'salaire', 'dirham', 'dirhams', 'maroc', 'marocain', 'marocaine', 'temps',
        'plein', 'partiel', 'contrat', 'ville', 'region', 'mission', 'missions',
        'profil', 'profils', 'experience', 'competence', 'competences', 'equipe',
        'postuler', 'entretien', 'conseil', 'conseils', 'video', 'chaine', 'travail',
        'عمل', 'وظيفة', 'شركة', 'مطلوب', 'مطلوبة', 'البحث', 'فرصة', 'راتب', 'درهم',
        'المغرب', 'الخبرة', 'التجربة', 'الملف', 'الترشح', 'مقابلة', 'نصائح', 'فيديو',
        'قناة', 'منصب', 'شغل', 'قطاع', 'مهنة',
    ];

    /**
     * @return array{passed: bool, violations: list<array{rule: string, detail: string}>, guidance: string, keywords: array{matched: int, total: int}}
     */
    public function audit(array $script, SourceRecord $record, EditorialConfig $config): array
    {
        $narration = trim((string) ($script['narration'] ?? ''));
        $title = (string) $record->field('title');
        $sourceText = $this->fold(implode("\n", [
            $record->field('title'),
            $record->field('company'),
            $record->field('location'),
            $record->field('contract_type'),
            $record->field('salary'),
            $record->field('description'),
            $record->field('requirements'),
            $record->field('benefits'),
        ]));

        $violations = [];
        $guidance = [];

        $keywords = $this->jobKeywords($record);
        $matched = $this->countMatches($narration, $keywords);
        $needed = min(2, count($keywords));

        if ($keywords !== [] && $matched < $needed) {
            $violations[] = [
                'rule' => 'audit_job_specific',
                'detail' => 'the narration does not reuse the trade terms of the record ('.implode(', ', array_slice($keywords, 0, 6)).')',
            ];
            $guidance[] = 'Rewrite the job-specific tips movement with 3 concrete tips for "'.$title.'", using the real vocabulary of the record ('.implode(', ', array_slice($keywords, 0, 6)).'). Each tip must name a gesture, a tool, a document or a phrase the candidate can use tomorrow. Generic advice does not count.';
        }

        foreach ($this->unsupportedClaims($narration, $sourceText) as $claim) {
            $violations[] = ['rule' => 'audit_unsupported_requirement', 'detail' => $claim];
        }

        if ($violations !== [] && $guidance === []) {
            $guidance[] = 'Remove every requirement claim (diploma, years of experience, age) that is not written in the source record. Present preparation advice as "prepare for..." instead of stating a condition of the employer.';
        }

        return [
            'passed' => $violations === [],
            'violations' => $violations,
            'guidance' => implode("\n", array_unique($guidance)),
            'keywords' => ['matched' => $matched, 'total' => count($keywords)],
            'checked_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Meaningful trade terms: title first, then requirements, then the
     * beginning of the description. Company and place names are excluded
     * because every script repeats them, which would prove nothing.
     *
     * @return list<string>
     */
    private function jobKeywords(SourceRecord $record): array
    {
        $excluded = $this->tokenSet(
            $record->field('company').' '.$record->field('location').' '.$record->field('salary')
        );

        $sources = [
            $record->field('title'),
            $record->field('requirements'),
            mb_substr($record->field('description'), 0, 700),
        ];

        $keywords = [];

        foreach ($sources as $text) {
            foreach (array_keys($this->tokenSet($text)) as $token) {
                if (isset($excluded[$token]) || isset($keywords[$token])) {
                    continue;
                }
                $keywords[$token] = true;
            }
            if (count($keywords) >= 25) {
                break;
            }
        }

        return array_slice(array_keys($keywords), 0, 25);
    }

    /** @return array<string, true> */
    private function tokenSet(string $text): array
    {
        $text = $this->fold($text);
        $parts = preg_split('/[^\p{L}\p{N}]+/u', $text) ?: [];
        $set = [];

        foreach ($parts as $token) {
            $token = trim($token);
            $min = preg_match('/\p{Arabic}/u', $token) === 1 ? 3 : 4;

            if (mb_strlen($token) < $min || in_array($token, self::STOPWORDS, true)) {
                continue;
            }

            $set[$token] = true;
        }

        return $set;
    }

    private function countMatches(string $narration, array $keywords): int
    {
        $tokens = array_keys($this->tokenSet($narration));
        $matched = 0;

        foreach ($keywords as $keyword) {
            foreach ($tokens as $token) {
                if ($this->sameStem($keyword, $token)) {
                    $matched++;
                    break;
                }
            }
        }

        return $matched;
    }

    /** Loose stem match so chauffeur/chauffeurs and شاحنة/شاحنات count. */
    private function sameStem(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }

        $limit = preg_match('/\p{Arabic}/u', $a) === 1 ? 4 : 5;
        $len = min($limit, mb_strlen($a), mb_strlen($b));

        if ($len < 3) {
            return false;
        }

        return mb_substr($a, 0, $len) === mb_substr($b, 0, $len);
    }

    /**
     * Claims that the employer requires a diploma, a number of years or an
     * age: only flagged when the record never mentions the term.
     *
     * @return list<string>
     */
    private function unsupportedClaims(string $narration, string $sourceText): array
    {
        $narration = $this->fold($narration);
        $sourceText = $this->fold($sourceText);
        $claims = [];

        $diploma = [
            '/(dipl[oô]me|master|licence|baccalaur[ée]at|\bbac\b)[^.!?]{0,50}(exig|requis|obligatoire|n[ée]cessaire|demand[ée])/iu',
            '/(exig|requis|obligatoire|n[ée]cessaire|demand[ée])[^.!?]{0,50}(dipl[oô]me|master|licence|baccalaur[ée]at|\bbac\b)/iu',
            '/(شهادة|دبلوم|باك)[^.!؟]{0,50}(مطلوب|مطلوبة|إلزامي|ضروري|يجب|يشترط)/u',
            '/(مطلوب|مطلوبة|إلزامي|ضروري|يجب|يشترط)[^.!؟]{0,50}(شهادة|دبلوم|باك)/u',
        ];

        foreach ($diploma as $pattern) {
            if (@preg_match($pattern, $narration) === 1
                && @preg_match('/dipl[oô]me|master|licence|baccalaur|\bbac\b|شهادة|دبلوم|باك/iu', $sourceText) !== 1) {
                $claims[] = 'the script states a diploma requirement that the record does not contain';
                break;
            }
        }

        $experience = [
            '/(il faut|vous devez|le poste exige|minimum|au moins)[^.!?]{0,40}(\d+|deux|trois|quatre|cinq|six|sept|huit|neuf|dix)\s*(ans|ann[ée]es)[^.!?]{0,20}(exp[ée]rience)?/iu',
            '/(مطلوب|مطلوبة|إلزامي|ضروري|يجب|يشترط)[^.!؟]{0,40}(\d+|سنتان|سنتين|ثلاث|أربع|خمس|ست|سبع|ثمان|تسع|عشر)[^.!؟]{0,20}(سنوات|سنين|خبرة|الخبرة)/u',
        ];

        foreach ($experience as $pattern) {
            if (@preg_match($pattern, $narration) === 1
                && @preg_match('/(\d+|ans|ann[ée]es|exp[ée]rience|سنوات|سنين|خبرة|الخبرة)/iu', $sourceText) !== 1) {
                $claims[] = 'the script states a years-of-experience requirement that the record does not contain';
                break;
            }
        }

        $age = [
            '/(moins de|maximum|au plus|age de|âgé de|âgée de)[^.!?]{0,20}(\d{2}|vingt|trente|quarante)\s*ans/iu',
            '/(أقل من|على الأكثر|الحد الأقصى)[^.!؟]{0,20}(\d{1,2}|عشرين|ثلاثين|أربعين)\s*(سنة|عام)/u',
        ];

        foreach ($age as $pattern) {
            if (@preg_match($pattern, $narration) === 1
                && @preg_match('/(\d{1,2}\s*ans|\bage\b|moins de|أقل من|سنة|عام)/iu', $sourceText) !== 1) {
                $claims[] = 'the script states an age requirement that the record does not contain';
                break;
            }
        }

        return $claims;
    }

    private function fold(string $text): string
    {
        // Harakat are separate code points: without stripping them every
        // Arabic word would be split during tokenization.
        $text = preg_replace('/[\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}]/u', '', $text) ?? $text;
        $text = mb_strtolower(trim($text));

        if (preg_match('/\p{Arabic}/u', $text) === 1) {
            return $text;
        }

        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT', $text);

        return $ascii !== false ? strtolower($ascii) : $text;
    }
}
