<?php

namespace App\Services\Selection;

use App\Support\SourceRecord;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * LECTURE SEULE de la sélection quotidienne écrite par L4.
 *
 * Renvoie, pour un jour, les offres retenues par chaîne et le SourceRecord
 * correspondant (construit depuis la vue des offres validées). L2 ne crée
 * ainsi que les runs du jour : une vidéo par chaîne, pas de flood.
 */
class SelectionReader
{
    public function isEnabled(): bool
    {
        return (bool) config('sources.selection.enabled', true);
    }

    public function table(): string
    {
        return (string) config('sources.selection.table', 'l4_daily_selections');
    }

    /**
     * @return Collection<int, object{offer_id: string, channel_code: string, score: float, record: SourceRecord}>
     */
    public function forDate(?Carbon $date = null): Collection
    {
        $timezone = (string) config('sources.selection.timezone', 'Africa/Casablanca');
        $date = ($date ?? Carbon::now($timezone))->copy()->timezone($timezone)->startOfDay();

        $connection = (string) config('sources.connection', 'source');
        $selectionTable = $this->table();
        $view = trim((string) config('sources.table', ''));

        if ($view === '') {
            return collect();
        }

        $rows = DB::connection($connection)
            ->table($selectionTable.' as s')
            ->join($view.' as o', 'o.id', '=', 's.offer_id')
            ->whereDate('s.selection_date', $date->toDateString())
            ->whereIn('s.status', ['selected', 'consumed'])
            ->orderByRaw('COALESCE(s.slot, 1) asc')
            ->orderBy('s.channel_code')
            ->get([
                's.offer_id',
                's.channel_code',
                's.slot',
                's.score',
                's.offer_table',
                'o.title',
                'o.company',
                'o.location',
                'o.contract_type',
                'o.salary',
                'o.description',
                'o.requirements',
                'o.benefits',
                'o.category',
                'o.url',
            ]);

        return $rows->map(function ($row): object {
            $fields = [
                'title' => $row->title,
                'company' => $row->company,
                'location' => $row->location,
                'contract_type' => $row->contract_type,
                'salary' => $row->salary,
                'description' => $row->description,
                'requirements' => $row->requirements,
                'benefits' => $row->benefits,
                'category' => $row->category,
                'url' => $row->url,
            ];

            $record = new SourceRecord(
                (string) $row->offer_id,
                (string) ($row->offer_table ?: config('sources.table')),
                trim((string) ($row->category ?? '')),
                $fields,
                (array) $row,
            );

            return (object) [
                'offer_id' => (string) $row->offer_id,
                'channel_code' => strtolower((string) $row->channel_code) === 'ar' ? 'ar' : 'fr',
                'slot' => (int) ($row->slot ?? 1),
                'score' => (float) $row->score,
                'record' => $record,
            ];
        });
    }

    public function describe(): string
    {
        return sprintf(
            'sélection quotidienne `%s` (L4), vue des offres `%s`',
            $this->table(),
            (string) config('sources.table')
        );
    }
}
