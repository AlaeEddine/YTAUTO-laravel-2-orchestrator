<?php

namespace App\Models;

use App\Enums\PipelineStatus;
use App\Enums\ReviewStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class PipelineRun extends Model
{
    protected $table = 'pipeline_runs';

    protected $fillable = [
        'source_id',
        'source_table',
        'variant',
        'intake_mode',
        'source_fingerprint',
        'source_snapshot',
        'category',
        'editorial_config_id',
        'llm_provider_id',
        'status',
        'current_step',
        'step_attempts',
        'auto_retry_count',
        'active_token',
        'active_step',
        'error_message',
        'error_context',
        'started_at',
        'completed_at',
        'step_updated_at',
    ];

    protected $casts = [
        'source_snapshot' => 'array',
        'error_context' => 'array',
        'step_attempts' => 'integer',
        'auto_retry_count' => 'integer',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'step_updated_at' => 'datetime',
        'status' => PipelineStatus::class,
    ];

    /* RELATIONS */

    public function script(): HasOne
    {
        return $this->hasOne(GeneratedScript::class, 'run_id')->latestOfMany();
    }

    public function scripts(): HasMany
    {
        return $this->hasMany(GeneratedScript::class, 'run_id')->orderByDesc('id');
    }

    public function submission(): HasOne
    {
        return $this->hasOne(NarrationSubmission::class, 'run_id')->latestOfMany();
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(NarrationSubmission::class, 'run_id')->orderByDesc('id');
    }

    public function assets(): HasMany
    {
        return $this->hasMany(NarrationAsset::class, 'run_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(PipelineEvent::class, 'run_id')->orderByDesc('id');
    }

    public function editorialConfig()
    {
        return $this->belongsTo(EditorialConfig::class, 'editorial_config_id');
    }

    /* HELPERS */

    /** Status label for the dashboard. */
    public function statusLabel(): string
    {
        return $this->status->label();
    }

    /** Step (re)dispatch guards against duplicates and terminal states. */
    public function canDispatchStep(): bool
    {
        return ! $this->status->isTerminal()
            && $this->status !== PipelineStatus::AwaitingReview;
    }

    /**
     * Fingerprint of a source record: table + id + validated-status value,
     * so the exact same validated record can never start two runs.
     */
    public static function fingerprint(string $table, string $sourceId): string
    {
        return hash('sha256', $table.'|'.$sourceId);
    }

    /** True when a run already exists for this source record. */
    public static function alreadyProcessed(string $table, string $sourceId): bool
    {
        return static::where('source_table', $table)
            ->where('source_id', (string) $sourceId)
            ->exists();
    }

    public function scopeBusy($query)
    {
        $query->whereIn('status', PipelineStatus::busyStatuses());
    }

    public function scopeStalled($query, int $minutes)
    {
        $query->whereIn('status', PipelineStatus::busyStatuses())
            ->where('step_updated_at', '<', now()->subMinutes($minutes));
    }

    /** Nicely short "source #123" identification for logs and UI. */
    public function sourceRef(): string
    {
        return $this->source_table.'#'.$this->source_id;
    }

    /** Source reference including the language variant, unique per narration. */
    public function variantRef(): string
    {
        return $this->sourceRef().':'.($this->variant ?: 'fr');
    }
}
