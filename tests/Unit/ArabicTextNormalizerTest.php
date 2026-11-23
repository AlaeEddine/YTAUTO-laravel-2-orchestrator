<?php

namespace Tests\Unit;

use App\Services\Editorial\ScriptValidator;
use App\Support\ArabicTextNormalizer;
use PHPUnit\Framework\TestCase;

class ArabicTextNormalizerTest extends TestCase
{
    public function test_normalizes_accented_fes_and_short_casablanca_into_canonical_arabic_names(): void
    {
        $normalized = ArabicTextNormalizer::normalize("Fès et Casablanca, puis دار البيضاء وبدار البيضاء");

        $this->assertStringContainsString('فاس', $normalized);
        $this->assertStringContainsString('الدار البيضاء', $normalized);
        $this->assertStringContainsString('بالدار البيضاء', $normalized);
        $this->assertStringNotContainsString('الالدار', $normalized);
        $this->assertStringNotContainsString('دار البيضاء', str_replace('الدار البيضاء', '', $normalized));
    }

    public function test_is_idempotent_on_already_canonical_arabic_text(): void
    {
        $canonical = ArabicTextNormalizer::normalize('Fès, Casablanca');
        $twice = ArabicTextNormalizer::normalize($canonical);

        $this->assertSame($canonical, $twice);
        $this->assertStringNotContainsString('الالدار', $twice);
    }

    public function test_removes_salary_word_from_explicit_no_salary_remarks(): void
    {
        $normalized = ArabicTextNormalizer::normalize('بدون ذكر راتب محدد ولا يوجد ذكر للراتب في الإعلان');

        $this->assertStringNotContainsString('راتب', $normalized);
        $this->assertStringContainsString('مبلغ', $normalized);
    }

    public function test_real_arabic_validation_no_longer_rejects_translated_city_or_no_salary_remark(): void
    {
        // Same "forbidden unless in source" checks as the job-offer-ar config.
        $rules = [
            'min_words' => 1,
            'max_words' => 1000,
            'require_sections' => [],
            'forbidden_unless_in_source' => [
                '/(راتب|رواتب|مرتب|أجر|أجور|مدفوع|درهم|MAD|DH)/u' => 'salary or pay claim',
                '/(الرباط|الدار البيضاء|مراكش|فاس|طنجة|أكادير|سلا|مكناس|وجدة|القنيطرة|الجديدة|تطوان)/u' => 'city name transliterated into Arabic although the record spells it in Latin',
            ],
        ];

        $rawSource = "Formateur Senior\nFès\nCasablanca\nCDI";
        $source = ArabicTextNormalizer::normalize($rawSource);
        $script = [
            'introduction' => ArabicTextNormalizer::normalize('وظيفة في فاس وبدار البيضاء بدون ذكر راتب محدد'),
            'narration' => 'الشركة تبحث عن متدربين ومطورين في المدينتين',
            'conclusion' => 'قدم الآن عبر الرابط',
        ];

        // Le texte source brut (tel que ValidateScriptJob le lisait avant le
        // correctif) rejette encore la ville traduite : c'est ce qui faisait
        // rejouer l'LLM à chaque tentative.
        $withRawSource = ScriptValidator::validate($script, $rules, $rawSource, '');
        $this->assertFalse($withRawSource['passed']);

        $report = ScriptValidator::validate($script, $rules, $source, '');
        $this->assertTrue($report['passed'], json_encode($report['violations'], JSON_UNESCAPED_UNICODE));
    }
}
