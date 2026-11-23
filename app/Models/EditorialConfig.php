<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EditorialConfig extends Model
{
    protected $table = 'editorial_configs';

    protected $fillable = [
        'name',
        'slug',
        'category',
        'language',
        'audience',
        'tone',
        'video_format',
        'duration_minutes',
        'template_file',
        'template',
        'validation_rules',
        'narration_language',
        'narration_voice',
        'studio_options',
        'is_default',
        'is_active',
    ];

    protected $casts = [
        'validation_rules' => 'array',
        'studio_options' => 'array',
        'duration_minutes' => 'float',
        'is_default' => 'boolean',
        'is_active' => 'boolean',
    ];

    /** Default validation rules applied when a config has none of its own. */
    public static function defaultValidationRules(): array
    {
        return [
            'min_words' => 40,
            'max_words' => 900,
            'require_sections' => ['introduction', 'narration', 'conclusion'],
            'forbidden_patterns' => [
                '/\{\{[a-z_]+\}\}/i' => 'unresolved template placeholder',
                '/https?:\/\//i' => 'URL left in narration script',
            ],
        ];
    }

    /** Effective rules: config override merged over the defaults. */
    public function effectiveValidationRules(): array
    {
        return array_merge(static::defaultValidationRules(), $this->validation_rules ?? []);
    }
}
