<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Evenement de retour L2 -> L6, avec statut d'envoi et idempotence. */
class L6RecommendationEvent extends Model
{
    protected $table = 'l2_l6_recommendation_events';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'event_payload' => 'array',
            'feedback_response' => 'array',
            'sent_at' => 'immutable_datetime',
            'attempts' => 'integer',
        ];
    }

    public function recommendation(): BelongsTo
    {
        return $this->belongsTo(L6Recommendation::class, 'recommendation_id');
    }
}
