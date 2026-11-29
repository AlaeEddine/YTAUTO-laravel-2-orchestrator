<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Tracabilite recommendation L6 -> generation editoriale L2. */
class L6RecommendationUsage extends Model
{
    protected $table = 'l2_l6_recommendation_usages';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'applied_directives' => 'array',
            'pipeline_run_id' => 'integer',
            'generated_script_id' => 'integer',
        ];
    }

    public function recommendation(): BelongsTo
    {
        return $this->belongsTo(L6Recommendation::class, 'recommendation_id');
    }
}
