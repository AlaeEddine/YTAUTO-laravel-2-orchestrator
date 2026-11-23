<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PipelineEvent extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'pipeline_events';

    protected $fillable = [
        'run_id',
        'step',
        'status',
        'level',
        'message',
        'context',
        'created_at',
    ];

    protected $casts = [
        'context' => 'array',
        'created_at' => 'datetime',
    ];

    public function run(): BelongsTo
    {
        return $this->belongsTo(PipelineRun::class, 'run_id');
    }

    /** Append an execution-history entry (bounded context, never fails the caller). */
    public static function log(
        ?int $runId,
        string $step,
        string $status,
        string $message,
        array $context = [],
        string $level = 'info',
    ): self {
        try {
            return static::create([
                'run_id' => $runId,
                'step' => $step,
                'status' => $status,
                'level' => $level,
                'message' => str($message)->limit(4000)->toString(),
                'context' => $context,
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            // History logging must never break the pipeline itself.
            return new static();
        }
    }
}
