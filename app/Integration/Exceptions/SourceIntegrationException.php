<?php

namespace App\Integration\Exceptions;

use RuntimeException;

/**
 * Raised when the source-records reader cannot operate: missing table,
 * missing columns, unreachable database. Detected by pipeline:inspect-db.
 */
class SourceIntegrationException extends RuntimeException
{
    public static function notConfigured(string $what): self
    {
        return new self('Source integration not configured: '.$what.'. Set PIPELINE_SOURCE_TABLE and the column mappings in .env, then run `php artisan pipeline:inspect-db`.');
    }

    public static function schemaMismatch(string $what): self
    {
        return new self('Source table schema mismatch: '.$what.'. Re-run `php artisan pipeline:inspect-db` and align the PIPELINE_SOURCE_* / PIPELINE_FIELD_* values with the real columns.');
    }
}
