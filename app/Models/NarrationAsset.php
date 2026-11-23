<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NarrationAsset extends Model
{
    protected $table = 'narration_assets';

    protected $fillable = [
        'run_id',
        'submission_id',
        'kind',
        'disk',
        'path',
        'original_url',
        'mime_type',
        'size_bytes',
        'metadata',
        'registered_at',
    ];

    protected $casts = [
        'size_bytes' => 'integer',
        'metadata' => 'array',
        'registered_at' => 'datetime',
    ];

    public function run(): BelongsTo
    {
        return $this->belongsTo(PipelineRun::class, 'run_id');
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(NarrationSubmission::class, 'submission_id');
    }

    /** Absolute streaming URL (dashboard only) for audio preview. */
    public function streamUrl(): string
    {
        return route('assets.stream', $this);
    }
}
