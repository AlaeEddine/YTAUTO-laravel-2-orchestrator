<?php

namespace App\Models;

use App\Enums\NarrationPhase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NarrationSubmission extends Model
{
    protected $table = 'narration_submissions';

    protected $fillable = [
        'run_id',
        'script_id',
        'external_id',
        'language',
        'voice',
        'submitted_at',
        'phase',
        'status_payload',
        'error_message',
        'completed_at',
        'failed_at',
        'connection_errors',
        'poll_started_at',
    ];

    protected $casts = [
        'submitted_at' => 'datetime',
        'completed_at' => 'datetime',
        'failed_at' => 'datetime',
        'poll_started_at' => 'datetime',
        'status_payload' => 'array',
        'connection_errors' => 'integer',
        'phase' => NarrationPhase::class,
    ];

    public function run(): BelongsTo
    {
        return $this->belongsTo(PipelineRun::class, 'run_id');
    }

    public function script(): BelongsTo
    {
        return $this->belongsTo(GeneratedScript::class, 'script_id');
    }

    /** True while the narration module has not finished (or failed) the job. */
    public function inFlight(): bool
    {
        return in_array($this->phase, [NarrationPhase::Pending, NarrationPhase::Generating, NarrationPhase::Unknown], true);
    }
}
