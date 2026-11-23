<?php

namespace Tests\Unit;

use App\Models\EditorialConfig;
use App\Services\Editorial\ScriptAuditor;
use App\Support\SourceRecord;
use PHPUnit\Framework\TestCase;

class ScriptAuditorTest extends TestCase
{
    private function auditor(): ScriptAuditor
    {
        return new ScriptAuditor;
    }

    private function config(): EditorialConfig
    {
        return new EditorialConfig(['name' => 'test', 'language' => 'fr']);
    }

    private function record(array $fields): SourceRecord
    {
        return new SourceRecord('1', 'offers', 'emploi', $fields + [
            'company' => 'Intersig Maroc',
            'location' => 'Casablanca',
            'description' => 'Livraison de marchandises.',
        ], []);
    }

    private function script(string $narration): array
    {
        return ['introduction' => 'Salam alaykoum.', 'narration' => $narration, 'conclusion' => 'Postulez !'];
    }

    public function test_generic_advice_fails_the_job_specific_check(): void
    {
        $record = $this->record([
            'title' => 'Chauffeur poids lourd',
            'requirements' => 'Permis C, 3 ans d experience',
        ]);

        $audit = $this->auditor()->audit(
            $this->script('Preparez votre CV. Arrivez en avance. Soyez poli. Relisez le dossier.'),
            $record,
            $this->config()
        );

        $this->assertFalse($audit['passed']);
        $this->assertSame('audit_job_specific', $audit['violations'][0]['rule']);
    }

    public function test_trade_specific_advice_passes(): void
    {
        $record = $this->record([
            'title' => 'Chauffeur poids lourd',
            'requirements' => 'Permis C, 3 ans d experience',
        ]);

        $audit = $this->auditor()->audit(
            $this->script('Preparez votre permis C. Verifiez le chargement. Expliquez vos tournees de livraison.'),
            $record,
            $this->config()
        );

        $this->assertTrue($audit['passed']);
    }

    public function test_invented_diploma_is_flagged(): void
    {
        $record = $this->record([
            'title' => 'Chauffeur poids lourd',
            'requirements' => 'Permis C',
        ]);

        $audit = $this->auditor()->audit(
            $this->script('Un diplome de technicien est exige. Preparez le permis C et le chargement.'),
            $record,
            $this->config()
        );

        $this->assertFalse($audit['passed']);
        $this->assertContains('audit_unsupported_requirement', array_column($audit['violations'], 'rule'));
    }

    public function test_requirement_stated_by_the_record_is_not_flagged(): void
    {
        $record = $this->record([
            'title' => 'Chauffeur poids lourd',
            'requirements' => 'Permis C, 3 ans d experience',
        ]);

        $audit = $this->auditor()->audit(
            $this->script('Chauffeur poids lourd: preparez le permis C. Verifiez le chargement. Il faut 3 ans d experience.'),
            $record,
            $this->config()
        );

        $this->assertTrue($audit['passed']);
    }

    public function test_vocalized_arabic_trade_terms_are_matched(): void
    {
        $record = $this->record([
            'title' => 'سائق شاحنة',
            'requirements' => 'رخصة السياقة، ثلاث سنوات من الخبرة',
        ]);

        $audit = $this->auditor()->audit(
            $this->script('سَائِقُ شَاحِنَةٍ. اسْتَعِدَّ لِرُخْصَةِ السِّيَاقَةِ. تَأَكَّدْ مِنْ سَلَامَةِ الْحُمُولَةِ.'),
            $record,
            $this->config()
        );

        $this->assertTrue($audit['passed']);
    }

    public function test_invented_arabic_diploma_is_flagged(): void
    {
        $record = $this->record([
            'title' => 'سائق شاحنة',
            'requirements' => 'رخصة السياقة',
        ]);

        $audit = $this->auditor()->audit(
            $this->script('يجب شهادة تقنية لهذا المنصب. سائق شاحنة ورخصة السياقة مطلوبة.'),
            $record,
            $this->config()
        );

        $this->assertFalse($audit['passed']);
        $this->assertSame('audit_unsupported_requirement', $audit['violations'][0]['rule']);
    }
}
