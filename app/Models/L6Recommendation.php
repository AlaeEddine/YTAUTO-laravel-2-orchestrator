<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Recommendation L6 telle que recue et decidee par L2. */
class L6Recommendation extends Model
{
    protected $table = 'l2_l6_recommendations';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'generated_at' => 'immutable_datetime',
            'received_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'confidence' => 'float',
            'sample_size' => 'integer',
            'version' => 'integer',
            'payload' => 'array',
            'evidence_summary' => 'array',
        ];
    }

    public function usages(): HasMany
    {
        return $this->hasMany(L6RecommendationUsage::class, 'recommendation_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(L6RecommendationEvent::class, 'recommendation_id');
    }

    public function isExpired(?\Carbon\CarbonInterface $at = null): bool
    {
        if ($this->expires_at === null) {
            return false;
        }

        return $this->expires_at->lte($at ?? now());
    }

    public function channel(): string
    {
        return strtolower(substr((string) $this->language, 0, 2));
    }
}
