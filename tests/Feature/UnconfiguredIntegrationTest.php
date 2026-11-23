<?php

namespace Tests\Feature;

use App\Jobs\GenerateScriptJob;
use App\Models\LlmProvider;
use App\Models\PipelineRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The honest-failure contract: an unconfigured narration integration
 * (or LLM) fails the run explicitly - the pipeline NEVER fakes a
 * successful narration.
 */
class UnconfiguredIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_submit_fails_explicitly_when_narration_is_not_configured(): void
    {
        config(['narration.base_url' => '']);

        $run = PipelineRun::create([
            'source_id' => '42',
            'source_table' => 'source_records',
            'source_fingerprint' => PipelineRun::fingerprint('source_records', '42'),
            'source_snapshot' => ['id' => 42, 'title' => 'Poste', 'status' => 'validated'],
            'category' => null,
            'status' => 'validating_script',
            'current_step' => 'validate_script',
            'step_attempts' => 0,
        ]);

        // A script row so SubmitNarrationJob has something to submit.
        $script = \App\Models\GeneratedScript::create([
            'run_id' => $run->id,
            'language' => 'fr',
            'title' => 'Test',
            'body' => str_repeat('mot ', 30),
            'review_status' => 'approved',
            'validation_report' => ['passed' => true],
        ]);

        \App\Jobs\SubmitNarrationJob::dispatch($run->id, $script->id);

        $run->refresh();

        $this->assertSame('failed', $run->status->value);
        $this->assertStringContainsString('not configured', (string) $run->error_message);
        $this->assertStringContainsString('NARRATION_BASE_URL', (string) $run->error_message);
    }

    public function test_generation_fails_explicitly_when_no_llm_provider_is_configured(): void
    {
        $run = PipelineRun::create([
            'source_id' => '43',
            'source_table' => 'source_records',
            'source_fingerprint' => PipelineRun::fingerprint('source_records', '43'),
            'source_snapshot' => ['id' => 43, 'title' => 'Poste', 'status' => 'validated'],
            'category' => 'job_offer',
            'status' => 'new',
            'step_attempts' => 0,
        ]);

        GenerateScriptJob::dispatch($run->id);

        $run->refresh();

        $this->assertSame('failed', $run->status->value);
        $this->assertStringContainsString('editorial configuration', (string) $run->error_message);

        $this->assertDatabaseCount('generated_scripts', 0);
    }

    public function test_provider_without_base_url_is_rejected_not_faked(): void
    {
        $provider = LlmProvider::create([
            'name' => 'empty llm',
            'driver' => 'llamacpp',
            'base_url' => '',
            'model' => 'm',
            'is_default' => true,
            'is_active' => true,
        ]);

        $this->assertFalse($provider->isConfigured());

        $this->expectException(\App\Services\Llm\LlmException::class);
        $this->expectExceptionMessage('no base URL');

        app(\App\Services\Llm\LlmManager::class)->complete($provider, [['role' => 'user', 'content' => 'x']]);
    }
}
