<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProcessingSetting extends Model
{
    protected $table = 'processing_settings';

    protected $fillable = [
        'id', 'auto_enabled', 'frequency_minutes', 'batch_size',
        'review_required', 'script_max_attempts',
        'narration_submit_max_attempts', 'poll_interval_seconds',
        'max_poll_minutes', 'stall_minutes',
        'last_scan_at', 'last_scan_result',
    ];

    protected $casts = [
        'auto_enabled' => 'boolean',
        'frequency_minutes' => 'integer',
        'batch_size' => 'integer',
        'review_required' => 'boolean',
        'script_max_attempts' => 'integer',
        'narration_submit_max_attempts' => 'integer',
        'poll_interval_seconds' => 'integer',
        'max_poll_minutes' => 'integer',
        'stall_minutes' => 'integer',
        'last_scan_at' => 'datetime',
        'last_scan_result' => 'array',
    ];

    /**
     * The single settings row that drives the automated pipeline.
     * Seeded from config('pipeline.defaults') on first access.
     */
    public static function get(): self
    {
        $row = static::find(1);

        if ($row !== null) {
            return $row;
        }

        $d = config('pipeline.defaults', []);

        return static::create([
            'id' => 1,
            'auto_enabled' => (bool) config('pipeline.auto_enabled', true),
            'frequency_minutes' => (int) ($d['frequency_minutes'] ?? 5),
            'batch_size' => (int) ($d['batch_size'] ?? 20),
            'review_required' => (bool) ($d['review_required'] ?? false),
            'script_max_attempts' => (int) ($d['script_max_attempts'] ?? 5),
            'narration_submit_max_attempts' => (int) ($d['narration_submit_max_attempts'] ?? 3),
            'poll_interval_seconds' => (int) ($d['poll_interval_seconds'] ?? 15),
            'max_poll_minutes' => (int) ($d['max_poll_minutes'] ?? 780),
            'stall_minutes' => (int) ($d['stall_minutes'] ?? 30),
        ]);
    }

    /** Runtime view of the current settings, always in sync with the row. */
    public static function current(): self
    {
        return static::get();
    }

    public function maxAttemptsFor(string $step): int
    {
        return match ($step) {
            'generate_script', 'validate_script' => max(1, $this->script_max_attempts),
            'submit_narration' => max(1, $this->narration_submit_max_attempts),
            default => 3,
        };
    }
}
