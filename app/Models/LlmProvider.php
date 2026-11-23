<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LlmProvider extends Model
{
    public const DRIVERS = ['llamacpp', 'openai_compatible', 'ollama'];

    protected $table = 'llm_providers';

    protected $fillable = [
        'name',
        'driver',
        'base_url',
        'api_key',
        'model',
        'is_default',
        'is_active',
        'params',
    ];

    protected $casts = [
        'is_default' => 'boolean',
        'is_active' => 'boolean',
        'params' => 'array',
    ];

    protected $hidden = ['api_key'];

    /**
     * Resolve the provider for a run: explicit id, then the active default.
     * Returns null when none is configured - callers must fail explicitly,
     * never fall back to a fake provider.
     */
    public static function resolve(?int $id = null): ?self
    {
        if ($id !== null) {
            $provider = static::where('id', $id)->where('is_active', true)->first();
            if ($provider !== null) {
                return $provider;
            }
        }

        return static::where('is_default', true)->where('is_active', true)->first();
    }

    public function isConfigured(): bool
    {
        return $this->base_url !== null && trim((string) $this->base_url) !== '';
    }

    /** Generation parameters with sane fallbacks. */
    public function generationParams(): array
    {
        $p = $this->params ?? [];

        return [
            'temperature' => (float) ($p['temperature'] ?? 0.7),
            'max_tokens' => (int) ($p['max_tokens'] ?? 2048),
            'top_p' => isset($p['top_p']) ? (float) $p['top_p'] : null,
            'timeout_seconds' => (int) ($p['timeout_seconds'] ?? config('llm.defaults.timeout_seconds', 120)),
            'supports_response_format' => (bool) ($p['supports_response_format'] ?? config('llm.defaults.supports_response_format', true)),
        ];
    }
}
