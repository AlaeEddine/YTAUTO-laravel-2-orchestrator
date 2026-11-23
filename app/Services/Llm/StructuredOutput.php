<?php

namespace App\Services\Llm;

/**
 * Extracts a JSON object from an LLM answer and repairs common
 * deviations (code fences, trailing prose). Bounded by
 * config('llm.json_repair_max_attempts') upstream.
 */
class StructuredOutput
{
    /**
     * @throws LlmException when no JSON object can be recovered.
     */
    public static function parseObject(string $content): array
    {
        $trimmed = trim($content);

        // 1) Direct object.
        if (str_starts_with($trimmed, '{')) {
            $decoded = json_decode($trimmed, true);

            if (is_array($decoded)) {
                return self::mergeDuplicateSections($decoded, $trimmed);
            }
        }

        // 2) Fenced block: ```json ... ``` or ``` ... ```.
        if (preg_match('/```(?:json)?\s*(\{.*?\})\s*```/s', $trimmed, $m)) {
            $decoded = json_decode($m[1], true);

            if (is_array($decoded)) {
                return self::mergeDuplicateSections($decoded, $m[1]);
            }
        }

        // 3) First {...} span in the text.
        $start = strpos($trimmed, '{');

        if ($start !== false) {
            $end = strrpos($trimmed, '}');

            if ($end !== false && $end > $start) {
                $span = substr($trimmed, $start, $end - $start + 1);
                $decoded = json_decode($span, true);

                if (is_array($decoded)) {
                    return self::mergeDuplicateSections($decoded, $span);
                }
            }
        }

        $length = mb_strlen($trimmed);

        throw new LlmException(
            'Could not parse a JSON object from the LLM answer ('.$length.' chars'
            .($length > 0 ? ', tail: "'.mb_substr($trimmed, -120).'"' : '').'): '
            .mb_substr($trimmed, 0, 120)
        );
    }

    /**
     * The local model writes multi-part narration by repeating the same
     * "narration" key (one per movement). json_decode keeps only the
     * last duplicate, silently dropping the rest of the script: merge
     * every occurrence in textual order instead.
     */
    private static function mergeDuplicateSections(array $data, string $raw): array
    {
        if (! isset($data['script']) || ! is_array($data['script'])) {
            return $data;
        }

        foreach (['introduction', 'narration', 'conclusion'] as $section) {
            if (! is_string($data['script'][$section] ?? null)) {
                continue;
            }

            $pattern = '/"'.preg_quote($section, '/').'"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/s';

            if (preg_match_all($pattern, $raw, $matches) < 2) {
                continue;
            }

            $parts = [];

            foreach ($matches[1] as $encoded) {
                $decoded = json_decode('"'.$encoded.'"');

                if (is_string($decoded) && trim($decoded) !== '') {
                    $parts[] = trim($decoded);
                }
            }

            if (count($parts) > 1) {
                $data['script'][$section] = implode("\n\n", $parts);
            }
        }

        return $data;
    }
}
