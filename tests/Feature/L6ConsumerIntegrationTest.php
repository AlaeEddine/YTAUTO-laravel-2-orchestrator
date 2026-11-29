<?php

namespace Tests\Feature;

use App\Jobs\ScanSourcesJob;
use App\Models\EditorialConfig;
use App\Models\L6Recommendation;
use App\Models\L6RecommendationEvent;
use App\Models\L6RecommendationUsage;
use App\Models\LlmProvider;
use App\Models\PipelineRun;
use App\Services\L6\L6IntegrationException;
use App\Services\L6\RecommendationIntakeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Integration L6 -> L2 simulee de bout en bout : export HTTP faux, validation,
 * decision explicite, injection dans la generation reelle, retour L6 faux.
 * Aucune base production, aucun appel reseel, aucune publication.
 */
class L6ConsumerIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const CONTRACT = 'ytautomation.l6.strategies/v1';
    private const SECRET = 'integration-shared-secret';

    /** @var array<int,array<string,mixed>> */
    private array $feedbackCalls = [];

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
            'l6_integration.enabled' => true,
            'l6_integration.editorial_injection_enabled' => true,
            'l6_integration.base_url' => 'http://l6.test',
            'l6_integration.export_secret' => self::SECRET,
            'l6_integration.feedback_secret' => self::SECRET,
            'l6_integration.validity_minutes' => 1440,
            'l6_integration.retry' => 0,
            'narration.base_url' => 'http://narration.test',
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

        $this->seed(\Database\Seeders\DefaultsSeeder::class);
        EditorialConfig::where('language', 'ar')->update(['is_active' => false]);
        LlmProvider::where('driver', 'llamacpp')->update([
            'base_url' => 'http://llm.test',
            'model' => 'test-model',
        ]);
        Storage::fake(config('narration.storage_disk', 'local'));
    }

    private function intake(): RecommendationIntakeService
    {
        return app(RecommendationIntakeService::class);
    }

    /** @param array<string,mixed> $coreOverrides */
    private function item(array $coreOverrides = [], ?string $forceHash = null): array
    {
        $core = array_merge([
            'id' => 101,
            'strategy' => 'hook_max_duration',
            'language' => 'fr',
            'scope' => 'scripts futurs',
            'recommendation' => ['hook_max_duration' => 7, 'job_intro_priority' => 'high'],
            'confidence' => 0.82,
            'sample_size' => 12,
            'status' => 'applied',
            'version' => 1,
            'target_system' => 'L2',
            'contract_version' => self::CONTRACT,
            'evidence_summary' => [
                'problem' => 'Retention variable.',
                'observation' => 'Hook court observe.',
                'period' => '90 derniers jours',
            ],
        ], $coreOverrides);

        $hash = hash('sha256', json_encode($core, JSON_THROW_ON_ERROR
            | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));

        return $core + ['payload_hash' => $forceHash ?? $hash];
    }

    /**
     * @param array<int,array<string,mixed>> $items
     */
    private function fakeL6(
        array $items,
        ?string $generatedAt = null,
        bool $badSignature = false,
        ?int $statusCode = null,
        bool $timeout = false
    ): void {
        // Chaque scenario repart d'une factory HTTP vierge : les stubs
        // Laravel se fusionnent sinon et le premier (mauvaise signature)
        // continuerait a repondre aux scenarios suivants.
        Http::swap(new \Illuminate\Http\Client\Factory());
        $this->feedbackCalls = [];
        $envelope = [
            'contract' => self::CONTRACT,
            'generated_at' => $generatedAt ?? now()->toIso8601String(),
            'count' => count($items),
            'strategies' => $items,
        ];
        $body = json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $timestamp = now()->toIso8601String();
        $headers = [
            'Content-Type' => 'application/json',
            'X-L6-Timestamp' => $timestamp,
            'X-L6-Signature' => $badSignature
                ? 'sha256=deadbeef'
                : 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, self::SECRET),
        ];

        $exportStub = $timeout
            ? function (Request $request) {
                throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out');
            }
            : Http::response($body, $statusCode ?? 200, $headers);

        Http::fake([
            'http://l6.test/api/v1/strategies/feedback' => function (Request $request) {
                $this->feedbackCalls[] = json_decode($request->body(), true);

                return Http::response([
                    'contract' => self::CONTRACT,
                    'created' => true,
                    'event_key' => 'l6-event-key',
                ], 201);
            },
            'http://l6.test/api/v1/strategies' => $exportStub,
        ]);
    }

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

    private function fakeEditorialHttp(): void
    {
        $script = json_encode($this->validScript(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        Http::fake([
            '*llm.test/v1/chat/completions*' => Http::response([
                'choices' => [['message' => ['content' => $script]]],
                'usage' => ['total_tokens' => 350],
            ], 200),
            '*narration.test*/audio' => Http::response('AUDIO-BYTES-123456', 200, ['Content-Type' => 'audio/mpeg']),
            '*narration.test*/jobs/*' => Http::response(['id' => 'job-abc-123', 'status' => 'completed', 'duration' => 74], 200),
            '*narration.test*jobs' => Http::response(['id' => 'job-abc-123'], 200),
        ]);
    }

    public function test_pull_valide_stockage_provenance_et_doublon(): void
    {
        $fr = $this->item();
        $ar = $this->item([
            'id' => 102,
            'strategy' => 'salary_position',
            'language' => 'ar',
            'recommendation' => ['salary_position' => 'early_when_available'],
        ]);
        $this->fakeL6([$fr, $ar]);

        $stats = $this->intake()->pull();
        $this->assertSame(['received' => 2, 'duplicates' => 0, 'invalid' => 0, 'expired' => 0, 'revoked' => 0], $stats);
        $this->assertSame(2, L6Recommendation::count());

        $stored = L6Recommendation::where('l6_recommendation_id', 101)->first();
        $this->assertNotNull($stored);
        $this->assertSame(self::CONTRACT, $stored->contract_version);
        $this->assertSame($fr['payload_hash'], $stored->payload_hash);
        $this->assertSame('received', $stored->decision);
        $this->assertSame('fr', $stored->channel());
        $this->assertSame(2, L6RecommendationEvent::where('event', 'received')->where('feedback_status', 'sent')->count());

        $again = $this->intake()->pull();
        $this->assertSame(2, $again['duplicates']);
        $this->assertSame(2, L6Recommendation::count());
        $this->assertSame(2, L6RecommendationEvent::where('event', 'received')->count());
    }

    public function test_integrite_invalide_est_rejetee_sans_creation(): void
    {
        $this->fakeL6([$this->item([], str_repeat('b', 64))]);

        $stats = $this->intake()->pull();

        $this->assertSame(1, $stats['invalid']);
        $this->assertSame(0, L6Recommendation::count());
        $this->assertSame(0, L6RecommendationEvent::count());
    }

    public function test_signature_invalide_auth_invalide_et_timeout_sont_explicites(): void
    {
        $this->fakeL6([$this->item()], badSignature: true);
        try {
            $this->intake()->pull();
            $this->fail('Signature invalide aurait du etre refusee.');
        } catch (L6IntegrationException $e) {
            $this->assertStringContainsString('Signature L6 invalide', $e->getMessage());
        }

        $this->fakeL6([$this->item()], statusCode: 401);
        try {
            $this->intake()->pull();
            $this->fail('HTTP 401 aurait du etre refuse.');
        } catch (L6IntegrationException $e) {
            $this->assertStringContainsString('Authentification L6 invalide', $e->getMessage());
        }

        $this->fakeL6([$this->item()], timeout: true);
        try {
            $this->intake()->pull();
            $this->fail('Timeout aurait du etre refuse.');
        } catch (L6IntegrationException $e) {
            $this->assertStringContainsString('indisponible ou timeout', $e->getMessage());
        }

        $this->assertSame(0, L6Recommendation::count());
    }

    public function test_recommandation_expiree_et_revoquee_sont_visibles(): void
    {
        $this->fakeL6([$this->item()], generatedAt: now()->subMinutes(2000)->toIso8601String());
        $stats = $this->intake()->pull();
        $this->assertSame(1, $stats['expired']);
        $this->assertSame('expired', L6Recommendation::first()->decision);

        L6Recommendation::query()->update([
            'decision' => 'accepted',
            'decision_reason' => null,
            'decided_at' => now(),
        ]);
        $this->fakeL6([]);
        $stats = $this->intake()->pull();
        $this->assertSame(1, $stats['revoked']);
        $this->assertSame('revoked_or_not_exported_by_l6', L6Recommendation::first()->decision_reason);
        $this->assertSame('rejected', L6Recommendation::first()->decision);
    }

    public function test_langue_et_domaine_sont_strictement_respectes(): void
    {
        $this->fakeL6([
            $this->item(),
            $this->item([
                'id' => 102,
                'strategy' => 'salary_position',
                'language' => 'ar',
                'recommendation' => ['salary_position' => 'early_when_available'],
            ]),
            $this->item([
                'id' => 103,
                'strategy' => 'salary_position',
                'language' => 'fr',
                'recommendation' => ['salary_position' => 'early_when_available'],
            ]),
        ]);

        $this->intake()->pull();
        $this->intake()->accept(L6Recommendation::where('l6_recommendation_id', 101)->firstOrFail()->id);
        $this->intake()->accept(L6Recommendation::where('l6_recommendation_id', 102)->firstOrFail()->id);
        $this->intake()->reject(
            L6Recommendation::where('l6_recommendation_id', 103)->firstOrFail()->id,
            'rejected_by_operator'
        );

        $fr = app(RecommendationIntakeService::class)->directivesFor(EditorialConfig::where('language', 'fr')->firstOrFail());
        $ar = app(RecommendationIntakeService::class)->directivesFor(EditorialConfig::where('language', 'ar')->firstOrFail());

        $this->assertCount(1, $fr['directives']);
        $this->assertStringContainsString('hook_max_duration', $fr['directives'][0]);
        $this->assertStringNotContainsString('salary_position', implode(' ', $fr['directives']));

        $this->assertCount(1, $ar['directives']);
        $this->assertStringContainsString('salary_position', $ar['directives'][0]);
        $this->assertStringNotContainsString('hook_max_duration', implode(' ', $ar['directives']));
    }

    public function test_bout_en_bout_acceptee_utilisee_puis_rollback_avec_retour_l6(): void
    {
        $this->fakeL6([$this->item()]);
        $this->fakeEditorialHttp();

        $stats = $this->intake()->pull();
        $this->assertSame(1, $stats['received']);
        $recommendation = L6Recommendation::firstOrFail();

        $this->intake()->accept($recommendation->id, 'operator-test');
        $this->assertSame('accepted', $recommendation->fresh()->decision);
        $this->assertSame(0, L6RecommendationUsage::count(), 'acceptee ne signifie pas utilisee');

        \DB::table('source_records')->insertGetId([
            'title' => 'Developpeur Laravel',
            'company' => 'ACME',
            'location' => 'Paris Salaire mensuel : 42 000 MAD',
            'contract_type' => 'CDI',
            'description' => 'Nous cherchons un developpeur Laravel confirme.',
            'status' => 'validated',
        ]);

        (new ScanSourcesJob(force: true, legacy: true))->handle();
        $run = PipelineRun::firstOrFail();
        $script = $run->script()->firstOrFail();

        $usage = L6RecommendationUsage::firstOrFail();
        $this->assertSame($recommendation->id, $usage->recommendation_id);
        $this->assertSame($run->id, $usage->pipeline_run_id);
        $this->assertSame($script->id, $usage->generated_script_id);
        $this->assertSame('editorial_service.prompt', $usage->injection_point);
        $this->assertSame('applied', $usage->result);
        $this->assertSame('sent', $usage->l6_feedback_state);

        $metadata = $script->generation_metadata;
        $this->assertSame(101, $metadata['l6_recommendations'][0]['l6_recommendation_id']);
        $this->assertSame($recommendation->payload_hash, $metadata['l6_recommendations'][0]['payload_hash']);
        $this->assertStringContainsString('hook_max_duration', $script->generation_prompt);

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), '/api/v1/strategies/feedback')) {
                return false;
            }
            $payload = json_decode($request->body(), true);

            return ($payload['event'] ?? null) === 'applied'
                && ($payload['content_id'] ?? null) === 'generated_script:'.$this->generatedScriptId();
        });

        $this->intake()->rollback($recommendation->id, 'quality_review', 'operator-test');
        $this->assertSame('rejected', $recommendation->fresh()->decision);
        $this->assertSame('rollback', L6RecommendationUsage::firstOrFail()->result);
        $this->assertNotNull($script->fresh(), 'historique de generation conserve apres rollback');
        $this->assertSame(1, L6RecommendationEvent::where('event', 'rollback')->where('feedback_status', 'sent')->count());

        Http::assertSent(function (Request $request): bool {
            $payload = json_decode($request->body(), true);

            return str_contains($request->url(), '/api/v1/strategies/feedback')
                && ($payload['event'] ?? null) === 'rollback';
        });
    }

    private function generatedScriptId(): int
    {
        return (int) L6RecommendationUsage::firstOrFail()->generated_script_id;
    }

    public function test_reception_refusee_n_est_jamais_injectee(): void
    {
        $this->fakeL6([$this->item()]);
        $this->fakeEditorialHttp();

        $this->intake()->pull();
        $recommendation = L6Recommendation::firstOrFail();
        $this->intake()->reject($recommendation->id, 'policy_rejected', 'operator-test');

        $directives = $this->intake()->directivesFor(EditorialConfig::where('language', 'fr')->firstOrFail());
        $this->assertSame([], $directives['directives']);
        $this->assertSame(0, L6RecommendationUsage::count());
        $this->assertSame(1, L6RecommendationEvent::where('event', 'rejected')->where('feedback_status', 'sent')->count());
    }
}
