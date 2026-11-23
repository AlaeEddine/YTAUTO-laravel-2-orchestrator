<?php

namespace App\Console\Commands;

use App\Contracts\SourceReader;
use App\Models\PipelineRun;
use Illuminate\Console\Command;

/**
 * Pre-development inspection command (spec section 9): read the ACTUAL
 * source table, list its real columns, sample real rows, and report which
 * configured mappings are missing - so the .env can be aligned with the
 * real schema before the pipeline ever runs.
 */
class PipelineInspectDbCommand extends Command
{
    protected $signature = 'pipeline:inspect-db {--rows=3 : Sample rows to display}';

    protected $description = 'Inspect the actual source table: columns, sample rows, current column mapping';

    public function handle(SourceReader $reader): int
    {
        $this->line('Source: '.$reader->describe());
        $this->newLine();

        if (! $reader->isConfigured()) {
            $this->error('Source table not configured. Set PIPELINE_SOURCE_TABLE in .env first (see .env.example).');

            return self::FAILURE;
        }

        try {
            $columns = $reader->tableColumns();
        } catch (\Throwable $e) {
            $this->error('Could not read the source table: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Columns of '.config('sources.table').':');
        $this->table(['column'], array_map(static fn ($c) => [$c], $columns));
        $this->newLine();

        $this->info('Configured mapping (canonical field -> column):');
        $mappingRows = [];

        foreach ((array) config('sources.field_map', []) as $canonical => $column) {
            $present = in_array($column, $columns, true) || $column === '' || $column === null;
            $mappingRows[] = [$canonical, $column === '' ? '(empty)' : $column, $present ? 'OK' : 'MISSING'];
        }

        $this->table(['canonical field', 'configured column', 'present'], $mappingRows);
        $this->newLine();

        foreach (['id_column', 'status_column', 'category_column'] as $key) {
            $column = (string) config('sources.'.$key, '');
            $found = in_array($column, $columns, true);
            $this->line(sprintf(' %s "%s": %s', str_replace('_', ' ', $key), $column, $found ? 'found' : ($column === '' ? 'not set (optional)' : 'NOT FOUND - fix the mapping')));
        }
        $this->newLine();

        try {
            $rows = $reader->sampleRows((int) $this->option('rows'));
        } catch (\Throwable $e) {
            $this->warn('Could not sample rows: '.$e->getMessage());

            return self::SUCCESS;
        }

        $this->info('Sample rows (newest first):');

        foreach ($rows as $index => $row) {
            $this->line(' row '.($index + 1).': '.json_encode($row, JSON_UNESCAPED_UNICODE));
        }

        $this->newLine();

        $this->line('Validated values being detected: ['.implode(',', config('sources.validated_status_values', ['validated'])).']');
        $this->line('Runs already registered: '.PipelineRun::count());

        return self::SUCCESS;
    }
}
