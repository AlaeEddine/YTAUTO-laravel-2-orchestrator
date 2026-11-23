<?php

namespace App\Services\Editorial;

/**
 * Validates a generated narration script against the configured rules
 * (word counts, required sections, forbidden patterns). Returns a report
 * array - it never throws: validation failure is data, not an exception.
 */
class ScriptValidator
{
    /**
     * @param  array  $script  ['introduction' => ..., 'narration' => ..., 'conclusion' => ...]
     * @param  array  $rules   EditorialConfig::effectiveValidationRules()
     * @param  string  $sourceText  canonical source prose, for claim checks
     * @param  string  $title  video title, checked against the same content rules
     * @return array  ['passed' => bool, 'violations' => [['rule' => ..., 'detail' => ...]], 'word_count' => int]
     */
    public static function validate(array $script, array $rules, string $sourceText = '', string $title = ''): array
    {
        $violations = [];
        $sections = $rules['require_sections'] ?? ['introduction', 'narration', 'conclusion'];

        foreach ($rules['require_sections'] ?? $sections as $section) {
            $value = trim((string) ($script[$section] ?? ''));

            if ($value === '') {
                $violations[] = ['rule' => 'require_sections', 'detail' => 'missing or empty section: '.$section];
            }
        }

        $fullText = trim(($script['introduction'] ?? '')."\n".($script['narration'] ?? '')."\n".($script['conclusion'] ?? ''));
        $guardText = trim($title) === '' ? $fullText : trim($title)."\n".$fullText;
        // Scripts are produced without harakat; the strip is defensive so
        // configured patterns also match manually pasted diacritics.
        $guardText = self::stripArabicMarks($guardText);
        $sourceText = self::stripArabicMarks($sourceText);
        $words = count(preg_split('/\s+/u', $fullText) ?: []);

        $min = (int) ($rules['min_words'] ?? 0);
        $max = (int) ($rules['max_words'] ?? PHP_INT_MAX);

        if ($words < $min) {
            $violations[] = ['rule' => 'min_words', 'detail' => "script has {$words} words, minimum is {$min}"];
        }

        if ($words > $max) {
            $violations[] = ['rule' => 'max_words', 'detail' => "script has {$words} words, maximum is {$max}"];
        }

        foreach ((array) ($rules['forbidden_patterns'] ?? []) as $pattern => $label) {
            if (@preg_match($pattern, $guardText) === 1) {
                $violations[] = ['rule' => 'forbidden_patterns', 'detail' => (is_string($label) ? $label.' (' : '(').$pattern.') found in script'];
            }
        }

        // Claims that are legitimate only when the source record states
        // them (working time, deadlines, audience): reject them otherwise.
        foreach ((array) ($rules['forbidden_unless_in_source'] ?? []) as $pattern => $label) {
            if (self::matchesStandalone($pattern, $guardText) && ! self::matchesStandalone($pattern, $sourceText)) {
                $violations[] = ['rule' => 'forbidden_unless_in_source', 'detail' => (is_string($label) ? $label.' (' : '(').$pattern.') is not supported by the source record'];
            }
        }

        // Facts the source record makes mandatory (permits, seniority,
        // residence, salary hook): when the source states them, the script
        // must too. `section` limits the check to one section (or the
        // title); `first_sentence` limits it to that section's first
        // sentence, which is how the salary hook is enforced.
        foreach ((array) ($rules['required_facts'] ?? []) as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $pattern = $entry['pattern'] ?? null;
            $source = $entry['source'] ?? null;
            $label = is_string($entry['label'] ?? null) ? $entry['label'] : (string) $pattern;

            if (! is_string($pattern) || $pattern === '') {
                continue;
            }

            if (is_string($source) && $source !== '' && @preg_match($source, $sourceText) !== 1) {
                continue;
            }

            $scope = $fullText;
            $section = is_string($entry['section'] ?? null) ? $entry['section'] : null;

            if ($section === 'title') {
                $scope = $title;
            } elseif (is_string($section) && $section !== '') {
                $scope = (string) ($script[$section] ?? '');
            }

            if (($entry['first_sentence'] ?? false) === true) {
                $parts = preg_split('/(?<=[.!?…؟])\s+/u', trim($scope), 2);
                $scope = $parts[0] ?? '';
            }

            $scope = self::stripArabicMarks($scope);

            if (@preg_match($pattern, $scope) !== 1) {
                $violations[] = ['rule' => 'required_facts', 'detail' => $label.' is required by the source record but missing from the script'];
            }
        }

        return [
            'passed' => $violations === [],
            'violations' => $violations,
            'word_count' => $words,
            'checked_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Remove Arabic diacritics (harakat, tanween, shadda, sukūn, Quranic
     * marks) so patterns written without tashkeel still match vocalized
     * script, and vice versa.
     */
    private static function stripArabicMarks(string $text): string
    {
        return preg_replace('/[\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}]/u', '', $text) ?? $text;
    }

    /**
     * True when the pattern matches at least one occurrence surrounded by
     * non-letters. Name alternations (cities, companies) are written as
     * bare words: without this check «سلا» (Salé) matches inside «سلام»
     * and «فاس» inside «فاسي», rejecting valid Darija hooks.
     *
     * A glued Arabic preposition is tolerated before the match
     * (بمراكش، بالرباط) so prefixed transliterations are still caught
     * while «سلام» stays valid (it is followed by a letter).
     */
    private static function matchesStandalone(string $pattern, string $text): bool
    {
        if (@preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE) === false) {
            return false;
        }

        foreach ($matches[0] as [$match, $byteOffset]) {
            if ($match === '') {
                continue;
            }

            $charOffset = mb_strlen(substr($text, 0, $byteOffset));
            $before = $charOffset > 0 ? mb_substr($text, 0, $charOffset) : '';
            $after = mb_substr($text, $charOffset + mb_strlen($match), 1);

            if (preg_match('/^\p{L}$/u', $after) === 1) {
                continue;
            }

            if (preg_match('/^\p{L}$/u', mb_substr($before, -1)) !== 1
                || preg_match('/^(?:[وفبكل]|ال|لل|[وفبك]ال)$/u', mb_substr($before, -3)) === 1) {
                return true;
            }
        }

        return false;
    }
}
