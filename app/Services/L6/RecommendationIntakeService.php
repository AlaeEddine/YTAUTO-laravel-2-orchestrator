<?php

namespace App\Services\L6;

use App\Models\EditorialConfig;
use App\Models\L6Recommendation;
use App\Models\L6RecommendationEvent;
use App\Models\L6RecommendationUsage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Consommateur L6 : validation stricte, decision explicite, injection
 * limitee au domaine/langue/canal, tracabilite jusqu'au script genere.
 * Une recommandation recue n'est JAMAIS appliquee implicitement.
 */
class RecommendationIntakeService
{
    private const JSON_FLAGS = JSON_THROW_ON_ERROR
        | JSON_UNESCAPED_SLASHES
        | JSON_UNESCAPED_UNICODE
        | JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(private readonly L6StrategyClient $client)
    {
    }

    /** @return array{received:int, duplicates:int, invalid:int, expired:int, revoked:int} */
    public function pull(): array
    {
        $envelope = $this->client->fetchStrategies();
        $stats = ['received' => 0, 'duplicates' => 0, 'invalid' => 0, 'expired' => 0, 'revoked' => 0];
        $seen = [];

        foreach ($envelope['strategies'] as $item) {
            try {
                $normalized = $this->normalize($item, (string) $envelope['generated_at']);
            } catch (RuntimeException $e) {
                $stats['invalid']++;
                Log::warning('[L2/L6] recommandation ignoree : '.$e->getMessage());
                continue;
            }

            $seen[] = $normalized['l6_recommendation_id'];
            $existing = L6Recommendation::where('dedupe_key', $normalized['dedupe_key'])->first();

            if ($existing !== null) {
                $hashChanged = $existing->payload_hash !== $normalized['payload_hash'];
                $existing->forceFill([
                    'strategy_key' => $normalized['strategy_key'],
                    'language' => $normalized['language'],
                    'scope' => $normalized['scope'],
                    'l6_status' => $normalized['l6_status'],
                    'version' => $normalized['version'],
                    'payload_hash' => $normalized['payload_hash'],
                    'contract_version' => $normalized['contract_version'],
                    'generated_at' => $normalized['generated_at'],
                    'received_at' => now(),
                    'expires_at' => $normalized['expires_at'],
                    'confidence' => $normalized['confidence'],
                    'sample_size' => $normalized['sample_size'],
                    'payload' => $normalized['payload'],
                    'evidence_summary' => $normalized['evidence_summary'],
                ])->save();

                $stats['duplicates']++;
                if ($hashChanged) {
                    $this->sendEvent($existing, 'received', null, null, ['reason' => 'payload_updated']);
                }
                continue;
            }

            $expired = $normalized['expires_at']->lte(now());
            $recommendation = L6Recommendation::create([
                'l6_recommendation_id' => $normalized['l6_recommendation_id'],
                'dedupe_key' => $normalized['dedupe_key'],
                'strategy_key' => $normalized['strategy_key'],
                'language' => $normalized['language'],
                'scope' => $normalized['scope'],
                'l6_status' => $normalized['l6_status'],
                'version' => $normalized['version'],
                'payload_hash' => $normalized['payload_hash'],
                'contract_version' => $normalized['contract_version'],
                'generated_at' => $normalized['generated_at'],
                'received_at' => now(),
                'expires_at' => $normalized['expires_at'],
                'decision' => $expired ? 'expired' : 'received',
                'decision_reason' => $expired ? 'expired_at_intake' : null,
                'decided_at' => $expired ? now() : null,
                'confidence' => $normalized['confidence'],
                'sample_size' => $normalized['sample_size'],
                'payload' => $normalized['payload'],
                'evidence_summary' => $normalized['evidence_summary'],
            ]);

            if ($expired) {
                $stats['expired']++;
            } else {
                $stats['received']++;
            }

            $this->sendEvent($recommendation, 'received');
        }

        // Reconciliation conservative : un pull COMPLET (aucune pagination,
        // aucun filtre et sous la limite) permet de detecter une strategie
        // retiree/rollbackee cote L6. Jamais de suppression locale.
        if (count($seen) < (int) config('l6_integration.max_items', 200)) {
            $stats['revoked'] = $this->markNoLongerExported($seen);
        }

        return $stats;
    }

    public function accept(int $recommendationId, ?string $actor = null): L6Recommendation
    {
        $recommendation = L6Recommendation::findOrFail($recommendationId);

        if ($recommendation->decision !== 'received') {
            throw new RuntimeException(
                "[L2/L6] Acceptation refusee : decision {$recommendation->decision} (attendu received)."
            );
        }
        if ($recommendation->isExpired()) {
            throw new RuntimeException('[L2/L6] Acceptation refusee : recommandation expiree.');
        }

        $recommendation->forceFill([
            'decision' => 'accepted',
            'decision_reason' => null,
            'decision_actor' => $actor ?? (string) config('l6_integration.actor', 'l2-consumer'),
            'decided_at' => now(),
        ])->save();

        $this->sendEvent($recommendation, 'accepted');

        return $recommendation;
    }

    public function reject(int $recommendationId, string $reason = 'rejected_by_operator', ?string $actor = null): L6Recommendation
    {
        $recommendation = L6Recommendation::findOrFail($recommendationId);

        if (! in_array($recommendation->decision, ['received', 'accepted'], true)) {
            return $recommendation; // deja rejetee/expiree : idempotent
        }

        $recommendation->forceFill([
            'decision' => 'rejected',
            'decision_reason' => $reason,
            'decision_actor' => $actor ?? (string) config('l6_integration.actor', 'l2-consumer'),
            'decided_at' => now(),
        ])->save();

        $this->sendEvent($recommendation, 'rejected', null, null, ['reason' => $reason]);

        return $recommendation;
    }

    public function rollback(int $recommendationId, string $reason = 'rolled_back_by_l2', ?string $actor = null): L6Recommendation
    {
        $recommendation = L6Recommendation::findOrFail($recommendationId);

        $latest = $recommendation->usages()->latest('id')->first();
        $recommendation->forceFill([
            'decision' => 'rejected',
            'decision_reason' => $reason,
            'decision_actor' => $actor ?? (string) config('l6_integration.actor', 'l2-consumer'),
            'decided_at' => now(),
        ])->save();

        $recommendation->usages()->update(['result' => 'rollback']);

        $this->sendEvent(
            $recommendation,
            'rollback',
            $latest?->generated_script_id !== null ? 'generated_script:'.$latest->generated_script_id : null,
            'generated_script',
            ['reason' => $reason]
        );

        return $recommendation;
    }

    /**
     * Directives CONSEIL pour le prompt : jamais une valeur qui ecrase une
     * regle dure (verite source, validateur, bornes de mots du template).
     *
     * @return array{directives: array<int,string>, recommendations: array<int,array>}
     */
    public function directivesFor(EditorialConfig $config): array
    {
        if (! $this->editorialInjectionAllowed()) {
            return ['directives' => [], 'recommendations' => []];
        }

        $channel = strtolower(substr((string) $config->language, 0, 2));
        if (! in_array($channel, (array) config('l6_integration.allowed_languages'), true)) {
            return ['directives' => [], 'recommendations' => []];
        }

        $rows = L6Recommendation::where('decision', 'accepted')
            ->where('language', $channel)
            ->where(function ($query) {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->orderBy('strategy_key')
            ->orderByDesc('version')
            ->get();

        $directives = [];
        $used = [];
        $seenStrategies = [];

        foreach ($rows as $row) {
            if (isset($seenStrategies[$row->strategy_key])) {
                continue; // une seule version active par strategie
            }
            if (! in_array($row->strategy_key, (array) config('l6_integration.allowed_strategies'), true)) {
                continue;
            }
            if (! $this->scopeFits($row, $config)) {
                continue;
            }

            $directive = $this->directive($row);
            if ($directive === null) {
                continue;
            }

            $seenStrategies[$row->strategy_key] = true;
            $directives[] = $directive;
            $used[] = [
                'id' => $row->id,
                'l6_recommendation_id' => (int) $row->l6_recommendation_id,
                'strategy' => $row->strategy_key,
                'language' => $row->language,
                'version' => (int) $row->version,
                'payload_hash' => $row->payload_hash,
                'directive' => $directive,
            ];
        }

        return ['directives' => $directives, 'recommendations' => $used];
    }

    /** @param array<int,array> $used */
    public function recordUsageFromResult(int $runId, int $scriptId, string $language, array $used): void
    {
        if ($used === [] || ! $this->editorialInjectionAllowed()) {
            return;
        }

        foreach ($used as $entry) {
            $recommendation = L6Recommendation::find((int) ($entry['id'] ?? 0));
            if ($recommendation === null || $recommendation->decision !== 'accepted') {
                continue;
            }

            $usage = L6RecommendationUsage::updateOrCreate([
                'recommendation_id' => $recommendation->id,
                'generated_script_id' => $scriptId,
                'injection_point' => 'editorial_service.prompt',
            ], [
                'l6_recommendation_id' => (int) $recommendation->l6_recommendation_id,
                'pipeline_run_id' => $runId,
                'language' => $language,
                'applied_directives' => [$entry],
                'result' => 'applied',
            ]);

            $this->sendEvent(
                $recommendation,
                'applied',
                'generated_script:'.$scriptId,
                'generated_script',
                [
                    'run_id' => $runId,
                    'generated_script_id' => $scriptId,
                    'language' => $language,
                    'strategy' => $entry['strategy'] ?? $recommendation->strategy_key,
                ],
                $usage
            );
        }
    }

    /** @return array{contract:string,generated_at:string,count:int,strategies:array} */
    private function normalize(mixed $item, string $generatedAtRaw): array
    {
        if (! is_array($item)) {
            throw new RuntimeException('item non objet JSON');
        }

        $contract = (string) ($item['contract_version'] ?? '');
        if (! in_array($contract, (array) config('l6_integration.allowed_contracts'), true)) {
            throw new RuntimeException("contrat inattendu {$contract}");
        }
        if ((string) ($item['target_system'] ?? '') !== 'L2') {
            throw new RuntimeException('target_system doit etre L2');
        }

        $status = (string) ($item['status'] ?? '');
        if (! in_array($status, (array) config('l6_integration.allowed_statuses'), true)) {
            throw new RuntimeException("statut non exportable {$status}");
        }

        $language = (string) ($item['language'] ?? '');
        if (! in_array($language, (array) config('l6_integration.allowed_languages'), true)) {
            throw new RuntimeException("langue non autorisee {$language}");
        }

        $strategy = (string) ($item['strategy'] ?? '');
        if ($strategy === '' || strlen($strategy) > 64) {
            throw new RuntimeException('strategy_key absent ou invalide');
        }

        $id = (int) ($item['id'] ?? 0);
        $version = (int) ($item['version'] ?? 0);
        $hash = strtolower((string) ($item['payload_hash'] ?? ''));
        if ($id <= 0 || $version <= 0 || preg_match('/^[a-f0-9]{64}$/', $hash) !== 1) {
            throw new RuntimeException('identifiant/version/hash invalide');
        }

        $action = $item['recommendation'] ?? null;
        if ($action instanceof \stdClass) {
            $action = (array) $action;
        }
        if (! is_array($action)) {
            throw new RuntimeException('action de recommendation invalide');
        }
        $actionForHash = $action === [] ? new \stdClass() : $action;

        $evidence = $item['evidence_summary'] ?? [];
        if (! is_array($evidence)) {
            throw new RuntimeException('evidence_summary invalide');
        }

        $core = [
            'id' => $id,
            'strategy' => $strategy,
            'language' => $language,
            'scope' => $item['scope'] ?? null,
            'recommendation' => $actionForHash,
            'confidence' => (float) ($item['confidence'] ?? 0),
            'sample_size' => (int) ($item['sample_size'] ?? 0),
            'status' => $status,
            'version' => $version,
            'target_system' => 'L2',
            'contract_version' => $contract,
            'evidence_summary' => [
                'problem' => (string) ($evidence['problem'] ?? ''),
                'observation' => (string) ($evidence['observation'] ?? ''),
                'period' => $evidence['period'] ?? null,
            ],
        ];

        $computed = hash('sha256', json_encode($core, self::JSON_FLAGS));
        if (! hash_equals($computed, $hash)) {
            throw new RuntimeException('payload_hash invalide (integrite L6)');
        }

        try {
            $generatedAt = Carbon::parse($generatedAtRaw);
        } catch (\Throwable) {
            throw new RuntimeException('generated_at invalide');
        }

        return [
            'l6_recommendation_id' => $id,
            'dedupe_key' => hash('sha256', implode('|', [
                $contract,
                (string) $id,
                $strategy,
                $language,
                (string) $version,
                json_encode($actionForHash, self::JSON_FLAGS),
            ])),
            'strategy_key' => $strategy,
            'language' => $language,
            'scope' => $item['scope'] !== null && $item['scope'] !== ''
                ? substr((string) $item['scope'], 0, 120)
                : null,
            'l6_status' => $status,
            'version' => $version,
            'payload_hash' => $hash,
            'contract_version' => $contract,
            'generated_at' => $generatedAt,
            'expires_at' => $generatedAt->copy()->addMinutes((int) config('l6_integration.validity_minutes', 1440)),
            'confidence' => (float) ($item['confidence'] ?? 0),
            'sample_size' => (int) ($item['sample_size'] ?? 0),
            'payload' => $item,
            'evidence_summary' => $evidence,
        ];
    }

    private function markNoLongerExported(array $seen): int
    {
        $rows = L6Recommendation::whereNotIn('l6_recommendation_id', $seen)
            ->whereIn('decision', ['received', 'accepted'])
            ->get();

        $count = 0;
        foreach ($rows as $row) {
            $row->forceFill([
                'decision' => 'rejected',
                'decision_reason' => 'revoked_or_not_exported_by_l6',
                'decision_actor' => 'l6-reconciliation',
                'decided_at' => now(),
            ])->save();

            $this->sendEvent($row, 'rejected', null, null, ['reason' => 'revoked_or_not_exported_by_l6']);
            $count++;
        }

        return $count;
    }

    private function scopeFits(L6Recommendation $row, EditorialConfig $config): bool
    {
        $scope = strtolower(trim((string) $row->scope));
        if ($scope === '') {
            return true;
        }
        if (str_contains($scope, 'miniature') || str_contains($scope, 'thumbnail')) {
            return false; // hors moteur editorial L2
        }
        if (str_contains($scope, 'script') || str_contains($scope, 'hook')
            || str_contains($scope, 'titre') || str_contains($scope, 'title')) {
            return true;
        }

        $category = strtolower((string) $config->category);

        return $category !== '' && str_contains($scope, $category);
    }

    private function directive(L6Recommendation $row): ?string
    {
        $action = is_array($row->payload['recommendation'] ?? null)
            ? $row->payload['recommendation']
            : [];
        $version = (int) $row->version;

        return match ($row->strategy_key) {
            'hook_max_duration' => $row->channel() === 'ar'
                ? "L6 hook_max_duration v{$version}: ابدأ بذكر الوظيفة في الجملة الأولى؛ اجعل الاستهلال قصيرًا عندما يكون الراتب معلنًا في المصدر."
                : "L6 hook_max_duration v{$version}: présente le poste dès la première phrase ; hook court uniquement si le salaire figure dans la source.",
            'script_target_length' => $row->channel() === 'ar'
                ? "L6 script_target_length v{$version}: اجعل السرد أكثر إيجازًا مع احترام الحدود الصارمة للقالب عدد الكلمات."
                : "L6 script_target_length v{$version}: vise un script plus concis, sans jamais enfreindre les bornes de mots du template.",
            'salary_position' => $row->channel() === 'ar'
                ? "L6 salary_position v{$version}: اذكر الراتب مبكرًا فقط إذا كان معلنًا في مصدر المعلومات؛ لا تخترع أي مبلغ."
                : "L6 salary_position v{$version}: présente le salaire tôt uniquement s'il figure dans la fiche source ; ne jamais inventer de montant.",
            default => null,
        };
    }

    private function editorialInjectionAllowed(): bool
    {
        return (bool) config('l6_integration.enabled')
            && (bool) config('l6_integration.editorial_injection_enabled');
    }

    private function sendEvent(
        L6Recommendation $recommendation,
        string $event,
        ?string $contentId = null,
        ?string $contentType = null,
        array $eventPayload = [],
        ?L6RecommendationUsage $usage = null
    ): L6RecommendationEvent {
        $occurredAt = now()->toIso8601String();
        $eventKey = hash('sha256', implode('|', [
            $recommendation->contract_version,
            (string) $recommendation->l6_recommendation_id,
            $recommendation->payload_hash,
            $event,
            $contentId ?? '',
            $occurredAt,
        ]));

        $record = L6RecommendationEvent::firstOrCreate(['event_key' => $eventKey], [
            'recommendation_id' => $recommendation->id,
            'l6_recommendation_id' => (int) $recommendation->l6_recommendation_id,
            'event' => $event,
            'l2_content_id' => $contentId,
            'l2_content_type' => $contentType,
            'event_payload' => $eventPayload,
            'feedback_status' => 'pending',
        ]);

        if (! (bool) config('l6_integration.enabled')) {
            $record->forceFill(['feedback_status' => 'skipped'])->save();
            $usage?->forceFill(['l6_feedback_state' => 'skipped'])->save();

            return $record;
        }

        try {
            $response = $this->client->sendFeedback([
                'contract_version' => $recommendation->contract_version,
                'recommendation_id' => (int) $recommendation->l6_recommendation_id,
                'payload_hash' => $recommendation->payload_hash,
                'payload' => $recommendation->payload,
                'event' => $event,
                'content_id' => $contentId,
                'content_type' => $contentType,
                'occurred_at' => $occurredAt,
                'event_payload' => $eventPayload,
                'idempotency_key' => $eventKey,
                'source' => 'L2',
                'actor' => (string) config('l6_integration.actor', 'l2-consumer'),
            ]);

            $record->forceFill([
                'feedback_status' => 'sent',
                'feedback_response' => $response,
                'attempts' => (int) $record->attempts + 1,
                'sent_at' => now(),
            ])->save();
            $usage?->forceFill(['l6_feedback_state' => 'sent'])->save();
        } catch (L6IntegrationException $e) {
            $record->forceFill([
                'feedback_status' => 'failed',
                'feedback_response' => ['error' => $e->getMessage()],
                'attempts' => (int) $record->attempts + 1,
            ])->save();
            $usage?->forceFill(['l6_feedback_state' => 'failed'])->save();
        }

        return $record;
    }
}
