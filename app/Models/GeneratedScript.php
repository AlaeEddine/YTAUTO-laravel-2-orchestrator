<?php

namespace App\Models;

use App\Enums\ReviewStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GeneratedScript extends Model
{
    protected $table = 'generated_scripts';

    protected $fillable = [
        'run_id',
        'editorial_config_id',
        'llm_provider_id',
        'language',
        'title',
        'body',
        'output_format',
        'estimated_duration_minutes',
        'review_status',
        'reviewed_by',
        'reviewed_at',
        'edited_manually',
        'generation_prompt',
        'generation_metadata',
        'validation_report',
        'validated_at',
    ];

    protected $casts = [
        'generation_metadata' => 'array',
        'validation_report' => 'array',
        'edited_manually' => 'boolean',
        'estimated_duration_minutes' => 'float',
        'reviewed_at' => 'datetime',
        'validated_at' => 'datetime',
        'review_status' => ReviewStatus::class,
    ];

    public function run(): BelongsTo
    {
        return $this->belongsTo(PipelineRun::class, 'run_id');
    }

    public function editorialConfig(): BelongsTo
    {
        return $this->belongsTo(EditorialConfig::class, 'editorial_config_id');
    }
}
