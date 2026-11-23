<?php

namespace Tests\Unit;

use App\Services\Editorial\ScriptValidator;
use PHPUnit\Framework\TestCase;

class ScriptValidatorTest extends TestCase
{
    private function rules(): array
    {
        return [
            'min_words' => 10,
            'max_words' => 40,
            'require_sections' => ['introduction', 'narration', 'conclusion'],
            'forbidden_patterns' => [
                '/\{\{[a-z_]+\}\}/i' => 'unresolved template placeholder',
            ],
        ];
    }

    private function script(array $overrides = []): array
    {
        return array_merge([
            'introduction' => 'Voici une excellente opportunite pour vous aujourd hui mes amis',
            'narration' => 'La societe recherche un developpeur experimente sur Paris pour un CDI',
            'conclusion' => 'Postulez des maintenant et a tres bientot dans une prochaine video',
        ], $overrides);
    }

    public function test_passes_when_all_rules_are_met(): void
    {
        $report = ScriptValidator::validate($this->script(), $this->rules());

        $this->assertTrue($report['passed']);
        $this->assertSame([], $report['violations']);
        $this->assertGreaterThan(10, $report['word_count']);
    }

    public function test_fails_when_a_section_is_missing(): void
    {
        $report = ScriptValidator::validate($this->script(['conclusion' => '']), $this->rules());

        $this->assertFalse($report['passed']);
        $this->assertStringContainsString('conclusion', (string) json_encode($report['violations']));
    }

    public function test_fails_below_min_words(): void
    {
        $report = ScriptValidator::validate(
            ['introduction' => 'court', 'narration' => 'court', 'conclusion' => 'court'],
            $this->rules()
        );

        $this->assertFalse($report['passed']);
        $this->assertStringContainsString('min_words', json_encode($report['violations']));
    }

    public function test_fails_on_forbidden_pattern(): void
    {
        $report = ScriptValidator::validate(
            $this->script(['narration' => 'Le poste {{company}} recrute immediatement des maintenant tres vite']),
            $this->rules()
        );

        $this->assertFalse($report['passed']);
        $this->assertStringContainsString('forbidden_patterns', json_encode($report['violations']));
    }

    public function test_fails_above_max_words(): void
    {
        $report = ScriptValidator::validate(
            $this->script(['narration' => str_repeat('mot ', 100)]),
            $this->rules()
        );

        $this->assertFalse($report['passed']);
        $this->assertStringContainsString('max_words', json_encode($report['violations']));
    }
}
