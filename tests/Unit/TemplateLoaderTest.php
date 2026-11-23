<?php

namespace Tests\Unit;

use App\Services\Editorial\TemplateLoader;
use PHPUnit\Framework\TestCase;

class TemplateLoaderTest extends TestCase
{
    public function test_shipped_job_offer_template_exists_and_has_placeholders(): void
    {
        $path = dirname(__DIR__, 2).'/resources/editorial-templates/job_offer_fr_v1.txt';

        $this->assertFileExists($path);

        $content = (string) file_get_contents($path);

        foreach (['{{source_fields}}', '{{language}}', '{{audience}}', '{{tone}}', '{{video_format}}', '{{duration_minutes}}', '{{category}}'] as $placeholder) {
            $this->assertStringContainsString($placeholder, $content);
        }

        // Structured output contract baked into the template.
        $this->assertStringContainsString('"introduction"', $content);
        $this->assertStringContainsString('"narration"', $content);
        $this->assertStringContainsString('"conclusion"', $content);
    }

    public function test_template_directives_enforce_factual_accuracy(): void
    {
        $content = (string) file_get_contents(
            dirname(__DIR__, 2).'/resources/editorial-templates/job_offer_fr_v1.txt'
        );

        $this->assertStringContainsString('ONLY information present in the source record', $content);
        $this->assertStringContainsString('NEVER invent', $content);
    }
}
