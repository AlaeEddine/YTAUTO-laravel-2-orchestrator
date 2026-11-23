<?php

namespace App\Contracts;

use App\Support\SourceRecord;

interface SourceReader
{
    /**
     * Read validated source records that have never been processed.
     *
     * @param  int  $limit  Maximum number of records to return.
     * @return SourceRecord[]|\Illuminate\Support\Collection
     */
    public function readNewValidated(int $limit = 20): \Illuminate\Support\Collection;

    /** Count validated records not yet picked up by the pipeline. */
    public function countNewValidated(): int;

    /** Human-readable description of the configured source. */
    public function describe(): string;

    /** True when the connection / table / columns are configured. */
    public function isConfigured(): bool;

    /** Column names of the actual source table (for inspection). */
    public function tableColumns(): array;

    /** Sample rows from the source table, for `pipeline:inspect-db`. */
    public function sampleRows(int $limit = 5): array;
}
