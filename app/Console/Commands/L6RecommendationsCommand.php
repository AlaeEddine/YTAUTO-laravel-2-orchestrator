<?php

namespace App\Console\Commands;

use App\Services\L6\L6IntegrationException;
use App\Services\L6\RecommendationIntakeService;
use Illuminate\Console\Command;
use RuntimeException;

/** Surface operationnelle simple : pull / liste / accept / reject / rollback. */
class L6RecommendationsCommand extends Command
{
    protected $signature = 'l6:recommendations
        {--pull : Recuperer les recommandations autorisees depuis L6}
        {--list : Afficher les recommandations et decisions localement}
        {--accept= : Accepter une recommendation L2 par son ID local}
        {--reject= : Refuser une recommendation L2 par son ID local}
        {--rollback= : Rollback d une recommendation acceptee/utilisee}
        {--reason= : Motif enregistre pour reject/rollback}
        {--actor= : Acteur trace dans L2 et renvoye a L6}';

    protected $description = 'Consommateur L6 : recevoir, decider et tracer les recommandations (aucune publication).';

    public function handle(RecommendationIntakeService $intake): int
    {
        $actor = $this->option('actor');
        $reason = $this->option('reason');

        try {
            if ($this->option('pull')) {
                $stats = $intake->pull();
                $this->info('Pull L6 : '.json_encode($stats, JSON_UNESCAPED_UNICODE));

                return self::SUCCESS;
            }

            if ($this->option('accept') !== null) {
                $recommendation = $intake->accept((int) $this->option('accept'), $actor);
                $this->info("Recommendation #{$recommendation->id} acceptee (L6 #{$recommendation->l6_recommendation_id}).");

                return self::SUCCESS;
            }

            if ($this->option('reject') !== null) {
                $recommendation = $intake->reject(
                    (int) $this->option('reject'),
                    $reason ?? 'rejected_by_operator',
                    $actor
                );
                $this->info("Recommendation #{$recommendation->id} refusee : {$recommendation->decision_reason}.");

                return self::SUCCESS;
            }

            if ($this->option('rollback') !== null) {
                $recommendation = $intake->rollback(
                    (int) $this->option('rollback'),
                    $reason ?? 'rolled_back_by_l2',
                    $actor
                );
                $this->info("Recommendation #{$recommendation->id} rollbackee ; historique d'utilisation conserve.");

                return self::SUCCESS;
            }

            $this->listRecommendations();

            return self::SUCCESS;
        } catch (L6IntegrationException|RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function listRecommendations(): void
    {
        $rows = \App\Models\L6Recommendation::query()
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn ($r): array => [
                'id' => $r->id,
                'l6_id' => $r->l6_recommendation_id,
                'strategy' => $r->strategy_key,
                'lang' => $r->language,
                'version' => $r->version,
                'decision' => $r->decision,
                'expire' => $r->expires_at?->toIso8601String() ?? '-',
                'hash' => substr($r->payload_hash, 0, 12),
            ])->all();

        if ($rows === []) {
            $this->warn('Aucune recommendation L6 enregistree. Lancer d\'abord --pull.');

            return;
        }

        $this->table(['ID', 'L6', 'Strategie', 'Lang', 'v', 'Decision', 'Expire', 'Hash'], $rows);
        $this->line('Evenements retour : '.json_encode([
            'received' => \App\Models\L6RecommendationEvent::where('event', 'received')->count(),
            'accepted' => \App\Models\L6RecommendationEvent::where('event', 'accepted')->count(),
            'rejected' => \App\Models\L6RecommendationEvent::where('event', 'rejected')->count(),
            'applied' => \App\Models\L6RecommendationEvent::where('event', 'applied')->count(),
            'sent' => \App\Models\L6RecommendationEvent::where('feedback_status', 'sent')->count(),
            'failed' => \App\Models\L6RecommendationEvent::where('feedback_status', 'failed')->count(),
        ], JSON_UNESCAPED_UNICODE));
    }
}
