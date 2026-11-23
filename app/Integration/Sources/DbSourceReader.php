<?php

namespace App\Integration\Sources;

use App\Contracts\SourceReader;
use App\Integration\Exceptions\SourceIntegrationException;
use App\Models\PipelineRun;
use App\Support\SourceRecord;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reads validated source records from the existing shared MySQL table.
 * READ-ONLY: never writes, never crawls, never manages source records.
 */
class DbSourceReader implements SourceReader
{
    private string $connection;
    private string $table;

    public function __construct()
    {
        $this->connection = (string) config('sources.connection', 'source');
        $this->table = trim((string) config('sources.table', ''));
    }

    public function isConfigured(): bool
    {
        try {
            $this->assertConfigured();
        } catch (SourceIntegrationException) {
            return false;
        }

        return true;
    }

    private function assertConfigured(): void
    {
        if ($this->table === '') {
            throw SourceIntegrationException::notConfigured('PIPELINE_SOURCE_TABLE is empty');
        }
    }

    /** Map a raw row onto the canonical SourceRecord. */
    private function toRecord(object $row): SourceRecord
    {
        $array = (array) $row;
        $fields = [];

        foreach ((array) config('sources.field_map', []) as $canonical => $column) {
            if ($column === '' || $column === null || ! array_key_exists($column, $array)) {
                continue;
            }
            $fields[$canonical] = $array[$column];
        }

        $categoryColumn = (string) config('sources.category_column', '');
        $category = '';

        if ($categoryColumn !== '' && array_key_exists($categoryColumn, $array) && is_scalar($array[$categoryColumn])) {
            $category = trim((string) $array[$categoryColumn]);
        } elseif (array_key_exists('category', $fields)) {
            $category = trim((string) ($fields['category'] ?? ''));
        }

        $idColumn = (string) config('sources.id_column', 'id');
        $sourceId = (string) ($array[$idColumn] ?? '');

        return new SourceRecord($sourceId, $this->table, $category, $fields, $array);
    }

    public function tableColumns(): array
    {
        if ($this->table === '') {
            throw SourceIntegrationException::notConfigured('PIPELINE_SOURCE_TABLE is empty');
        }

        return (array) DB::connection($this->connection)->getSchemaBuilder()
            ->getColumnListing($this->table);
    }

    public function sampleRows(int $limit = 5): array
    {
        if ($this->table === '') {
            throw SourceIntegrationException::notConfigured('PIPELINE_SOURCE_TABLE is empty');
        }

        $idColumn = (string) config('sources.id_column', 'id');

        return (array) DB::connection($this->connection)
            ->table($this->table)
            ->orderByDesc($idColumn)
            ->limit(max(1, $limit))
            ->get()
            ->map(static fn ($row) => (array) $row)
            ->all();
    }

    public function readNewValidated(int $limit = 20): Collection
    {
        $this->assertConfigured();

        $idColumn = (string) config('sources.id_column', 'id');
        $statusColumn = (string) config('sources.status_column', 'status');
        $validated = config('sources.validated_status_values', ['validated']);

        $processed = PipelineRun::where('source_table', $this->table)
            ->pluck('source_id')
            ->map(static fn ($id) => (string) $id)
            ->all();

        $rows = DB::connection($this->connection)
            ->table($this->table)
            ->whereIn($statusColumn, $validated)
            ->when($processed !== [], fn ($q) => $q->whereNotIn($idColumn, $processed))
            ->orderByDesc($idColumn)
            ->limit(max(1, $limit))
            ->get();

        return $rows->map(fn ($row) => $this->toRecord($row));
    }

    public function countNewValidated(): int
    {
        if (! $this->isConfigured()) {
            return 0;
        }

        $idColumn = (string) config('sources.id_column', 'id');
        $statusColumn = (string) config('sources.status_column', 'status');
        $validated = config('sources.validated_status_values', ['validated']);

        $processed = PipelineRun::where('source_table', $this->table)
            ->pluck('source_id')
            ->map(static fn ($id) => (string) $id)
            ->all();

        return (int) DB::connection($this->connection)
            ->table($this->table)
            ->whereIn($statusColumn, $validated)
            ->when($processed !== [], fn ($q) => $q->whereNotIn($idColumn, $processed))
            ->count();
    }

    public function describe(): string
    {
        try {
            $this->assertConfigured();
        } catch (SourceIntegrationException $e) {
            return 'NOT CONFIGURED: '.$e->getMessage();
        }

        return sprintf(
            'connection "%s", table "%s", validated status in [%s]',
            $this->connection,
            $this->table,
            implode(',', config('sources.validated_status_values', ['validated']))
        );
    }
}
