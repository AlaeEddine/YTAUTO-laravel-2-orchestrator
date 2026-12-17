<?php

namespace App\Jobs;

use App\Enums\PipelineStatus;
use App\Models\EditorialConfig;
use App\Models\PipelineEvent;
use App\Models\PipelineRun;
use App\Models\ProcessingSetting;
use App\Services\Pipeline\PipelineDispatcher;
use App\Services\Pipeline\PipelineOrchestrator;
use App\Services\Selection\SelectionReader;
use App\Support\OfferIdentity;
use App\Support\SourceRecord;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Scheduled (or manually forced) scan.
 *
 * Default mode: read L4's daily selection (`l4_daily_selections`) and
 * create only the runs chosen for today — one offer per channel, which
 * guarantees one video per channel per day instead of flooding the
 * pipeline with every validated offer.
 *
 * Legacy mode (`--legacy`): one run per validated source record, one per
 * active language config (kept for manual recovery only).
 *
 * Duplicate prevention is guaranteed by the unique
 * (source_table, source_id, variant) index + firstOrCreate.
 */
class ScanSourcesJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public function __construct(
        public readonly bool $force = false,
        public readonly bool $legacy = false,
    ) {}

    public function handle(): void
    {
        $settings = ProcessingSetting::current();

        if (! $this->force) {
            // Master switch: automatic processing may be paused here.
            if (! $settings->auto_enabled) {
                return;
            }

            // Throttle to the configured frequency (the scheduler ticks
            // every minute; this job decides when a real scan is due).
            $dueAt = $settings->last_scan_at?->addMinutes(max(1, $settings->frequency_minutes));

            if ($dueAt !== null && now()->lt($dueAt)) {
                return;
            }
        }

        $reader = app(\App\Contracts\SourceReader::class);

        // Mode normal : la sélection L4 du jour est traitée en priorité,
        // puis le générateur avance d'UNE offre si rien n'est en vol.
        if (! $this->legacy && config('sources.selection.enabled', true)) {
            $this->scanSelection($settings);
            $this->advanceOneOffer($settings);

            return;
        }

        if (! $reader->isConfigured()) {
            $settings->forceFill([
                'last_scan_at' => now(),
                'last_scan_result' => ['ok' => false, 'error' => 'source not configured', 'created' => 0],
            ])->save();

            PipelineEvent::log(null, 'intake', 'skipped', 'Source integration not configured (PIPELINE_SOURCE_TABLE empty?)');

            return;
        }

        $created = 0;
        $errors = 0;

        $records = $reader->readNewValidated(max(1, $settings->batch_size));

        foreach ($records as $record) {
            if (! $record instanceof \App\Support\SourceRecord || $record->sourceId === '') {
                continue;
            }

            try {
                foreach ($this->configsFor($record) as $config) {
                    $variant = strtolower((string) $config->language) ?: 'fr';

                    $run = PipelineRun::firstOrCreate(
                        [
                            'source_table' => $record->table,
                            'source_id' => $record->sourceId,
                            'variant' => $variant,
                        ],
                        [
                            'source_fingerprint' => PipelineRun::fingerprint($record->table, $record->sourceId),
                            'source_snapshot' => $record->raw,
                            'category' => $record->category !== '' ? $record->category : null,
                            'editorial_config_id' => $config->id,
                            'status' => PipelineStatus::Pending,
                            'started_at' => now(),
                            'step_updated_at' => now(),
                        ]
                    );

                    if ($run->wasRecentlyCreated) {
                        $created++;
                        PipelineEvent::log($run->id, 'intake', 'new', 'Detected validated source record '.$record->ref().' ('.$variant.')');
                        PipelineDispatcher::generate($run->id);
                    }
                }
            } catch (\Throwable $e) {
                $errors++;
                Log::error('pipeline: failed to create run for source record', ['source' => $record->ref(), 'error' => $e->getMessage()]);
            }
        }

        $settings->forceFill([
            'last_scan_at' => now(),
            'last_scan_result' => ['ok' => $errors === 0, 'created' => $created, 'scanned' => $records->count(), 'errors' => $errors],
        ])->save();
    }

    /**
     * Keep the generator busy, ONE offer at a time. L4 stays in charge of
     * uploads (2 videos / 24 h); this only guarantees that the next never-
     * processed validated offer is already being worked on when the previous
     * one finishes. No batch_size, no second offer while a job is in flight.
     */
    private function advanceOneOffer(ProcessingSetting $settings): void
    {
        if (! (bool) config('sources.selection.continuous_intake', true)) {
            return;
        }

        // ONE offer at a time. A run in `new` already owns its two generation
        // jobs (queued, or waiting for the watchdog) even before it gets a
        // token: counting only token holders lets the scan start a second
        // offer while the first one has not even begun. A terminal run (or
        // awaiting review, which the watchdog never restarts) frees the slot.
        //
        // Un run qui n'a plus bougé depuis `stall_minutes` est mort (worker
        // tué, budget de reprise épuisé) : il ne doit pas geler l'intake pour
        // toujours. C'est ce qui bloquait toute nouvelle offre pendant 3 jours
        // à cause de deux runs figés en `submitting_narration`.
        $stallMinutes = max(1, (int) $settings->stall_minutes);

        $occupied = PipelineRun::whereNotIn('status', [
            PipelineStatus::Completed->value,
            PipelineStatus::Failed->value,
            PipelineStatus::Cancelled->value,
            PipelineStatus::AwaitingReview->value,
        ])
            ->where(function ($query) use ($stallMinutes): void {
                $query->whereNull('step_updated_at')
                    ->orWhere('step_updated_at', '>=', now()->subMinutes($stallMinutes));
            })
            ->exists();

        if ($occupied) {
            return;
        }

        $reader = app(\App\Contracts\SourceReader::class);

        if (! $reader->isConfigured()) {
            return;
        }

        $created = 0;

        // On lit plusieurs candidats mais on n'en traite qu'UN : un repost
        // de la même offre (même entreprise + ville + famille de métier) est
        // écarté et le candidat suivant est examiné. C'est ce filtre qui
        // empêchait de publier quatre vidéos Foundever Casablanca de suite.
        $probe = max(1, (int) config('sources.selection.duplicate_probe', 15));

        // NEVER batch_size: one offer per scan, dispatched one job at a time.
        foreach ($reader->readNewValidated($probe) as $record) {
            if (! $record instanceof SourceRecord || $record->sourceId === '') {
                continue;
            }

            $taken = false;

            foreach ($this->configsFor($record) as $config) {
                $variant = strtolower((string) $config->language) ?: 'fr';

                if ($this->isRepostOfRecentOffer($record, $variant)) {
                    Log::info('pipeline: offre écartée (repost ou société déjà publiée récemment)', [
                        'source' => $record->ref(),
                        'variant' => $variant,
                        'detail' => OfferIdentity::detailKey($record->fields),
                        'company' => OfferIdentity::companyKey($record->fields),
                    ]);

                    continue;
                }

                $run = PipelineRun::firstOrCreate(
                    [
                        'source_table' => $record->table,
                        'source_id' => $record->sourceId,
                        'variant' => $variant,
                    ],
                    [
                        'source_fingerprint' => PipelineRun::fingerprint($record->table, $record->sourceId),
                        'source_snapshot' => $record->raw,
                        'category' => $record->category !== '' ? $record->category : null,
                        'editorial_config_id' => $config->id,
                        'status' => PipelineStatus::Pending,
                        'intake_mode' => 'continuous',
                        'started_at' => now(),
                        'step_updated_at' => now(),
                    ]
                );

                if (! $run->wasRecentlyCreated) {
                    continue;
                }

                $taken = true;
                $created++;
                PipelineEvent::log(
                    $run->id,
                    'intake',
                    'continuous',
                    'Offre #'.$record->sourceId.' prise automatiquement (une à la fois, sans sélection L4 en attente).'
                );
                PipelineDispatcher::generate($run->id);
            }

            // Une seule offre par scan : dès qu'elle est prise, on s'arrête.
            if ($taken) {
                break;
            }
        }

        if ($created === 0) {
            return;
        }

        $result = (array) ($settings->fresh()?->last_scan_result ?? []);
        $settings->forceFill([
            'last_scan_result' => array_merge($result, [
                'continuous' => $created,
                'created' => (int) ($result['created'] ?? 0) + $created,
            ]),
        ])->save();
    }

    /**
     * Une offre est un repost quand une offre DÉJÀ traitée récemment partage
     * la même identité métier (entreprise + ville + contrat + famille).
     *
     * Rekrute republie la même annonce sous un nouvel id ; sans ce filtre,
     * chaque republication produisait une nouvelle vidéo quasi identique.
     * Le garde-fou est inactif tant qu'entreprise, ville et famille ne sont
     * pas toutes renseignées : aucune offre légitime n'est bloquée sur une
     * donnée manquante.
     */
    private function isRepostOfRecentOffer(SourceRecord $record, string $variant): bool
    {
        if (! (bool) config('sources.selection.duplicate_guard', true)) {
            return false;
        }

        $detail = OfferIdentity::detailKey($record->fields);
        $company = OfferIdentity::companyKey($record->fields);

        if ($detail === null && $company === null) {
            return false;
        }

        $hardDays = max(1, (int) config('sources.selection.duplicate_window_days', 21));
        $cooldownDays = max(0, (int) config('sources.selection.company_cooldown_days', 3));
        $since = now()->subDays(max($hardDays, $cooldownDays));

        // Un run par VARIANTE : la version arabe d'une offre ne doit jamais
        // bloquer sa version française (et inversement). On exclut aussi
        // l'offre elle-même pour ne pas la bloquer face à son propre run.
        $runs = PipelineRun::query()
            ->where('source_table', $record->table)
            ->where('variant', $variant)
            ->where('created_at', '>=', $since)
            ->get(['source_id', 'created_at'])
            ->filter(static fn (PipelineRun $run): bool => (string) $run->source_id !== $record->sourceId);

        $runAt = [];

        foreach ($runs as $run) {
            $id = (string) $run->source_id;
            $at = $run->created_at;

            if ($at !== null && (! isset($runAt[$id]) || $at->greaterThan($runAt[$id]))) {
                $runAt[$id] = $at;
            }
        }

        if ($runAt === []) {
            return false;
        }

        $idColumn = (string) config('sources.id_column', 'id');
        $columns = [$idColumn];

        foreach (OfferIdentity::FIELDS as $field) {
            $column = (string) config('sources.field_map.'.$field, '');

            if ($column !== '' && ! in_array($column, $columns, true)) {
                $columns[] = $column;
            }
        }

        $titleColumn = (string) config('sources.field_map.title', 'title');

        if ($titleColumn !== '' && ! in_array($titleColumn, $columns, true)) {
            $columns[] = $titleColumn;
        }

        if (count($columns) < 2) {
            return false;
        }

        try {
            $rows = DB::connection((string) config('sources.connection'))
                ->table($record->table)
                ->whereIn($idColumn, array_keys($runAt))
                ->get($columns);
        } catch (\Throwable $e) {
            // Un schéma exotique ne doit jamais bloquer l'intake.
            Log::warning('pipeline: dedupe des offres ignoré', ['error' => $e->getMessage()]);

            return false;
        }

        $overlap = (float) config('sources.selection.duplicate_title_overlap', 0.45);
        $cooldownSince = now()->subDays($cooldownDays);
        $hardSince = now()->subDays($hardDays);

        foreach ($rows as $row) {
            $row = (array) $row;
            $id = (string) ($row[$idColumn] ?? '');
            $createdAt = $runAt[$id] ?? null;

            if ($createdAt === null) {
                continue;
            }

            $fields = [];

            foreach (OfferIdentity::FIELDS as $field) {
                $column = (string) config('sources.field_map.'.$field, '');
                $fields[$field] = $column !== '' ? ($row[$column] ?? null) : null;
            }

            // 1) Même société + même ville dans la fenêtre de repos : on
            //    laisse la main à une autre entreprise (jamais deux vidéos
            //    Foundever à la suite sur la même chaîne).
            if ($company !== null
                && $cooldownDays > 0
                && $createdAt->greaterThanOrEqualTo($cooldownSince)
                && OfferIdentity::companyKey($fields) === $company) {
                return true;
            }

            // 2) Même détail métier ET titre quasi identique : c'est un
            //    repost de la même annonce. Le titre seul ne suffit pas
            //    (Rekrute le réécrit) et le détail seul est trop large
            //    (CRIT publie plusieurs métiers dans la même famille).
            if ($detail !== null
                && $createdAt->greaterThanOrEqualTo($hardSince)
                && OfferIdentity::detailKey($fields) === $detail
                && OfferIdentity::titleSimilarity($record->fields['title'] ?? null, $row[$titleColumn] ?? null) >= $overlap) {
                return true;
            }
        }

        return false;
    }

    /**
     * Traite UNIQUEMENT l'offre choisie par L4 pour chaque chaîne.
     */
    private function scanSelection(ProcessingSetting $settings): void
    {
        $timezone = (string) config('sources.selection.timezone', 'Africa/Casablanca');
        $date = Carbon::now($timezone)->startOfDay();
        $reader = app(SelectionReader::class);

        try {
            $rows = $reader->forDate($date);
        } catch (\Throwable $e) {
            $settings->forceFill([
                'last_scan_at' => now(),
                'last_scan_result' => ['ok' => false, 'mode' => 'selection', 'error' => $e->getMessage(), 'created' => 0],
            ])->save();

            PipelineEvent::log(null, 'intake', 'failed', 'Lecture de la sélection L4 impossible : '.$e->getMessage(), [], 'error');

            return;
        }

        $created = 0;
        $errors = 0;

        if ($rows->isEmpty()) {
            $settings->forceFill([
                'last_scan_at' => now(),
                'last_scan_result' => [
                    'ok' => true, 'mode' => 'selection', 'date' => $date->toDateString(),
                    'selected' => 0, 'created' => 0,
                    'note' => 'Aucune sélection L4 pour ce jour.',
                ],
            ])->save();

            if (Cache::add('l2:selection-missing:'.$date->toDateString(), 1, 3600)) {
                PipelineEvent::log(null, 'intake', 'skipped', 'Aucune sélection L4 pour le '.$date->format('d/m/Y').' — lancez : php artisan l4:select');
            }

            return;
        }

        foreach ($rows as $selection) {
            try {
                $variant = $selection->channel_code;
                $config = $this->configForVariant($selection->record, $variant);

                if ($config === null) {
                    PipelineEvent::log(null, 'intake', 'skipped', "Aucune configuration éditoriale active pour la variante {$variant} (offre #{$selection->offer_id}).");

                    continue;
                }

                if ($this->isRepostOfRecentOffer($selection->record, $variant)) {
                    PipelineEvent::log(
                        null,
                        'intake',
                        'skipped',
                        "Offre #{$selection->offer_id} ({$variant}) écartée par l'anti-doublon : même société/ville déjà publiée récemment ou repost de la même annonce."
                    );

                    continue;
                }

                $run = PipelineRun::firstOrCreate(
                    [
                        'source_table' => $selection->record->table,
                        'source_id' => $selection->offer_id,
                        'variant' => $variant,
                    ],
                    [
                        'source_fingerprint' => PipelineRun::fingerprint($selection->record->table, $selection->offer_id),
                        'source_snapshot' => $selection->record->raw,
                        'category' => $selection->record->category !== '' ? $selection->record->category : null,
                        'editorial_config_id' => $config->id,
                        'status' => PipelineStatus::Pending,
                        'started_at' => now(),
                        'step_updated_at' => now(),
                    ]
                );

                if ($run->wasRecentlyCreated) {
                    $created++;
                    PipelineEvent::log(
                        $run->id,
                        'intake',
                        'selected',
                        sprintf('Offre #%s choisie par L4 pour %s le %s (score %.1f).', $selection->offer_id, $variant, $date->format('d/m/Y'), $selection->score)
                    );
                    PipelineDispatcher::generate($run->id);
                }
            } catch (\Throwable $e) {
                $errors++;
                Log::error('pipeline: failed to create run from L4 selection', [
                    'offer' => $selection->offer_id,
                    'channel' => $selection->channel_code,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Generation is NOT capped by the daily upload cadence: a selected
        // offer from the last week that never became a run is picked up here
        // (bounded by batch_size). L4 keeps the 1-per-language upload limit.
        $backlog = $this->scanMissedSelections($date, max(1, $settings->batch_size));
        $created += $backlog['created'];
        $errors += $backlog['errors'];

        $settings->forceFill([
            'last_scan_at' => now(),
            'last_scan_result' => [
                'ok' => $errors === 0,
                'mode' => 'selection',
                'date' => $date->toDateString(),
                'selected' => $rows->count(),
                'created' => $created,
                'backlog' => $backlog['created'],
                'errors' => $errors,
            ],
        ])->save();
    }

    /**
     * Catch up selections from previous days that have no pipeline run yet.
     * Failed runs are handled by the watchdog, so firstOrCreate never
     * duplicates them here.
     *
     * @return array{created: int, errors: int}
     */
    private function scanMissedSelections(Carbon $today, int $limit): array
    {
        $reader = app(SelectionReader::class);
        $created = 0;
        $errors = 0;

        for ($daysAgo = 1; $daysAgo <= 7 && $created < $limit; $daysAgo++) {
            $date = $today->copy()->subDays($daysAgo);

            foreach ($reader->forDate($date) as $selection) {
                if ($created >= $limit) {
                    break;
                }

                $variant = $selection->channel_code;
                $config = $this->configForVariant($selection->record, $variant);

                if ($config === null) {
                    continue;
                }

                if ($this->isRepostOfRecentOffer($selection->record, $variant)) {
                    continue;
                }

                try {
                    $run = PipelineRun::firstOrCreate(
                        [
                            'source_table' => $selection->record->table,
                            'source_id' => $selection->offer_id,
                            'variant' => $variant,
                        ],
                        [
                            'source_fingerprint' => PipelineRun::fingerprint($selection->record->table, $selection->offer_id),
                            'source_snapshot' => $selection->record->raw,
                            'category' => $selection->record->category !== '' ? $selection->record->category : null,
                            'editorial_config_id' => $config->id,
                            'status' => PipelineStatus::Pending,
                            'started_at' => now(),
                            'step_updated_at' => now(),
                        ]
                    );

                    if ($run->wasRecentlyCreated) {
                        $created++;
                        PipelineEvent::log($run->id, 'intake', 'backlog', 'Rattrapage: offre #'.$selection->offer_id.' ('.$variant.', '.$date->toDateString().').');
                        PipelineDispatcher::generate($run->id);
                    }
                } catch (\Throwable $e) {
                    $errors++;
                    Log::error('pipeline: failed to create backlog run from L4 selection', [
                        'offer' => $selection->offer_id,
                        'channel' => $variant,
                        'date' => $date->toDateString(),
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        return ['created' => $created, 'errors' => $errors];
    }

    /** Configuration éditoriale d'une variante (fr|ar) pour une offre. */
    private function configForVariant(\App\Support\SourceRecord $record, string $variant): ?EditorialConfig
    {
        $configs = EditorialConfig::where('is_active', true)->get()
            ->filter(static fn (EditorialConfig $config): bool => (strtolower((string) $config->language) ?: 'fr') === $variant);

        $matched = $configs->filter(static function (EditorialConfig $config) use ($record) {
            return $config->category === null
                || $config->category === ''
                || $config->category === $record->category;
        });

        if ($matched->isEmpty()) {
            $matched = $configs->where('is_default', true);
        }

        return $matched->sortByDesc('is_default')->first();
    }

    /**
     * Editorial configs applicable to a record: one per language variant,
     * category match first, default flag breaking ties. This is what turns
     * one offer into two videos (French + Arabic).
     *
     * @return list<EditorialConfig>
     */
    private function configsFor(\App\Support\SourceRecord $record): array
    {
        $configs = EditorialConfig::where('is_active', true)->get();

        $matched = $configs->filter(static function (EditorialConfig $config) use ($record) {
            return $config->category === null
                || $config->category === ''
                || $config->category === $record->category;
        });

        if ($matched->isEmpty()) {
            $matched = $configs->where('is_default', true);
        }

        $byLanguage = [];

        foreach ($matched->sortByDesc('is_default') as $config) {
            $language = strtolower((string) $config->language) ?: 'fr';
            $byLanguage[$language] ??= $config;
        }

        return array_values($byLanguage);
    }

    public function failed(\Throwable $e): void
    {
        PipelineEvent::log(null, 'intake', 'failed', 'Scan job failed: '.$e->getMessage(), [], 'error');
    }
}
