<?php

namespace Tests\Feature;

use App\Jobs\ScanSourcesJob;
use App\Models\LlmProvider;
use App\Models\PipelineRun;
use App\Models\ProcessingSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * End-to-end automated pipeline, driven exactly like production:
 * one validated source record -> script -> validation -> narration
 * submission -> polling -> asset registration -> completed.
 *
 * The LLM endpoint and the Livliv narration module are faked ONLY here,
 * at the HTTP boundary (Laravel Http::fake) - the production adapters
 * are the real ones, exercised against these endpoints.
 */
class PipelineEndToEndTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'sources.connection' => 'sqlite',
            'sources.table' => 'source_records',
            'sources.id_column' => 'id',
            'sources.status_column' => 'status',
            'sources.validated_status_values' => ['validated'],
            'sources.field_map' => [
                'title' => 'title',
                'company' => 'company',
                'location' => 'location',
                'contract_type' => 'contract_type',
                'description' => 'description',
            ],
        ]);

        if (! Schema::hasTable('source_records')) {
            Schema::create('source_records', function ($table) {
                $table->id();
                $table->string('title');
                $table->string('company');
                $table->string('location')->nullable();
                $table->string('contract_type')->nullable();
                $table->text('description')->nullable();
                $table->string('status');
                $table->timestamps();
            });
        }

        // Editorial config (defaults seeded) + a READY LLM provider.
        // Le seeder fournit désormais FR et AR ; ce scénario E2E cible
        // volontairement le flux FR seul (les compteurs sont par variante).
        $this->seed(\Database\Seeders\DefaultsSeeder::class);
        \App\Models\EditorialConfig::where('language', 'ar')->update(['is_active' => false]);

        LlmProvider::where('driver', 'llamacpp')->update([
            'base_url' => 'http://llm.test',
            'model' => 'test-model',
        ]);

        // Narration module endpoint.
        config(['narration.base_url' => 'http://narration.test']);

        Storage::fake(config('narration.storage_disk', 'local'));
    }

    /**
     * Le seeder active désormais les vraies règles éditoriales (450–640 mots,
     * salaire dans la première phrase et dans le titre). Tous les scénarios
     * doivent produire un script conforme, sinon ils valideraient un
     * comportement que la production rejette.
     *
     * @return array<string, mixed>
     */
    private function validScript(): array
    {
        $filler = str_repeat(
            'Nous vous invitons a decouvrir cette opportunite professionnelle au sein d une equipe engagee et forme a accompagner chaque jour les potentiels de chacun dans un environnement ou l ecoute et la qualite predominent. ',
            14
        );

        return [
            'title' => 'Poste Laravel chez ACME - Salaire : 42 000 MAD',
            'language' => 'fr',
            'output_format' => 'long_video',
            'estimated_duration_minutes' => 3.5,
            'script' => [
                'introduction' => 'Salaire mensuel : 42 000 MAD. Voici une opportunite interessante chez ACME pour les developpeurs aujourd hui mes amis.',
                'narration' => $filler,
                'conclusion' => 'N hesitez plus et postulez des maintenant pour ce poste nous nous retrouvons tres bientot.',
            ],
        ];
    }

    private function fakeHttp(): void
    {
        $script = $this->validScript();

        Http::fake([
            // LLM: llama.cpp normalization appends /v1.
            '*llm.test/v1/chat/completions*' => Http::response([
                'choices' => [['message' => ['content' => json_encode($script, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]],
                ],
                'usage' => ['total_tokens' => 350],
            ], 200),

            // Narration audio binary (most specific first). The gateway
            // prefixes paths with /api (config/narration.php).
            '*narration.test*/audio' => Http::response('AUDIO-BYTES-123456', 200, ['Content-Type' => 'audio/mpeg']),

            // Narration status: first generating, then completed. The
            // pipeline re-reads the status payload for metadata during the
            // asset fetch, so "completed" stays answered forever (real
            // behaviour of the module).
            '*narration.test*/jobs/*' => Http::sequence([
                Http::response(['id' => 'job-abc-123', 'status' => 'generating'], 200),
                Http::response(['id' => 'job-abc-123', 'status' => 'completed', 'duration' => 74, 'voice' => 'fr-FR-a'], 200),
            ])->whenEmpty(Http::response(['id' => 'job-abc-123', 'status' => 'completed', 'duration' => 74, 'voice' => 'fr-FR-a'], 200)),

            // Narration module submit.
            '*narration.test*jobs' => Http::response(['id' => 'job-abc-123'], 200),
        ]);
    }

    public function test_full_pipeline_completes_without_manual_intervention(): void
    {
        $this->fakeHttp();

        $sourceId = \DB::table('source_records')->insertGetId([
            'title' => 'Developpeur Laravel',
            'company' => 'ACME',
            // Le salaire est déclaré dans la source : les règles
            // « forbidden_unless_in_source » peuvent l'exiger dans le script.
            'location' => 'Paris Salaire mensuel : 42 000 MAD',
            'contract_type' => 'CDI',
            'description' => 'Nous cherchons un developpeur Laravel confirme.',
            'status' => 'validated',
        ]);

        // The pipeline entry point used in production.
        (new ScanSourcesJob(force: true, legacy: true))->handle();

        $run = PipelineRun::where('source_id', (string) $sourceId)->first();

        $this->assertNotNull($run, 'run was created');

        // ...and the queue is sync in the test env: every step ran inline.
        $run->refresh();

        $this->assertSame('completed', $run->status->value, 'run completed, actual error: '.$run->error_message);
        $this->assertNotNull($run->completed_at);

        // Script registered with metadata.
        $script = $run->script()->first();

        $this->assertNotNull($script);
        $this->assertSame('fr', $script->language);
        $this->assertSame('approved', $script->review_status->value);
        $this->assertTrue((bool) ($script->validation_report['passed'] ?? false));
        $this->assertStringContainsString('ACME', (string) $script->body);

        // Submission registered with the external job id.
        $submission = $run->submission()->first();

        $this->assertNotNull($submission);
        $this->assertSame('job-abc-123', $submission->external_id);
        $this->assertSame('completed', $submission->phase->value);

        // Audio asset registered and stored on the disk.
        $asset = $run->assets()->first();

        $this->assertNotNull($asset);
        $this->assertSame('audio', $asset->kind);
        $this->assertSame('audio/mpeg', $asset->mime_type);
        $this->assertSame(strlen('AUDIO-BYTES-123456'), $asset->size_bytes);

        Storage::disk($asset->disk)->assertExists($asset->path);

        // History written (intake + one transition/log per step + completion).
        $this->assertDatabaseCount('pipeline_events', 11);
        $this->assertDatabaseCount('pipeline_runs', 1);
        $this->assertDatabaseCount('narration_assets', 1);
    }

    public function test_narration_module_failure_fails_the_run_honestly(): void
    {
        $script = $this->validScript();

        Http::fake([
            '*llm.test/v1/chat/completions*' => Http::response([
                'choices' => [['message' => ['content' => json_encode($script)]],
                ],
            ], 200),

            '*narration.test*/audio' => Http::response('', 404),

            '*narration.test*/jobs/*' => Http::response([
                'id' => 'job-fail-1',
                'status' => 'failed',
                'error' => 'TTS engine crashed',
            ], 200),

            '*narration.test*jobs' => Http::response(['id' => 'job-fail-1'], 200),
        ]);

        \DB::table('source_records')->insert([
            'title' => 'Developpeur Laravel',
            'company' => 'ACME',
            'location' => 'Paris Salaire mensuel : 42 000 MAD',
            'status' => 'validated',
        ]);

        (new ScanSourcesJob(force: true, legacy: true))->handle();

        $run = PipelineRun::first();
        $run->refresh();

        $this->assertSame('failed', $run->status->value);
        $this->assertStringContainsString('TTS engine crashed', (string) $run->error_message);

        // Work done before the failure is preserved: the script and the
        // submission remain registered.
        $this->assertDatabaseCount('generated_scripts', 1);
        $this->assertDatabaseCount('narration_submissions', 1);
        $this->assertDatabaseCount('narration_assets', 0);
    }

    public function test_failed_run_can_be_retried_from_its_step(): void
    {
        // No LLM answer at first: generation fails (single attempt: no
        // retry backoff sleeps during the test).
        config(['llm.defaults.max_attempts' => 1]);

        // Http::fake() MERGES stubs (first registered wins), so the whole
        // scenario must be declared in ONE call: the first LLM call fails
        // with HTTP 500, every later call (the retry) succeeds.
        $script = $this->validScript();

        $llmSuccess = Http::response([
            'choices' => [['message' => ['content' => json_encode($script, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]],
            ],
            'usage' => ['total_tokens' => 350],
        ], 200);

        Http::fake([
            '*llm.test/v1/chat/completions*' => Http::sequence([
                Http::response([], 500),
                $llmSuccess,
            ])->whenEmpty($llmSuccess),

            '*narration.test*/audio' => Http::response('AUDIO-BYTES-123456', 200, ['Content-Type' => 'audio/mpeg']),

            '*narration.test*/jobs/*' => Http::sequence([
                Http::response(['id' => 'job-abc-123', 'status' => 'generating'], 200),
                Http::response(['id' => 'job-abc-123', 'status' => 'completed', 'duration' => 74, 'voice' => 'fr-FR-a'], 200),
            ])->whenEmpty(Http::response(['id' => 'job-abc-123', 'status' => 'completed', 'duration' => 74, 'voice' => 'fr-FR-a'], 200)),

            '*narration.test*jobs' => Http::response(['id' => 'job-abc-123'], 200),
        ]);

        \DB::table('source_records')->insert([
            'title' => 'Developpeur Laravel',
            'company' => 'ACME',
            'location' => 'Paris Salaire mensuel : 42 000 MAD',
            'status' => 'validated',
        ]);

        (new ScanSourcesJob(force: true, legacy: true))->handle();

        $run = PipelineRun::first();
        $run->refresh();

        $this->assertSame('failed', $run->status->value);

        // The module "comes back": a retry completes the same run -
        // a new source row must NOT be created.
        (new ScanSourcesJob(force: true, legacy: true))->handle(); // no-op: already has a run

        $this->artisan('pipeline:retry', ['run' => $run->id]);

        $run->refresh();

        $this->assertSame('completed', $run->status->value, 'retry completed, error: '.$run->error_message);
        $this->assertDatabaseCount('pipeline_runs', 1);
    }
}
