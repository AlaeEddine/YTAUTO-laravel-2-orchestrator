<?php

namespace App\Services\Editorial;

use App\Models\EditorialConfig;
use App\Support\SourceRecord;

/**
 * Fills an editorial template's {{placeholders}} with the canonical source
 * fields and the editorial configuration. The editorial layer stays fully
 * decoupled from infrastructure: it only sees SourceRecord + config.
 */
class PromptComposer
{
    public function compose(string $template, SourceRecord $record, EditorialConfig $config): string
    {
        $fields = [];

        foreach (['title', 'company', 'location', 'contract_type', 'salary', 'description', 'requirements', 'benefits', 'category', 'url'] as $name) {
            $value = $record->field($name);

            if ($value === '') {
                $value = '(absent de la fiche source / not present in the source record)';
            }

            $fields[] = strtoupper($name).': '.$value;
        }

        $values = [
            'source_fields' => implode("\n", $fields),
            'source_ref' => $record->ref(),
            'category' => $config->category,
            'language' => $config->language,
            'audience' => $config->audience,
            'tone' => $config->tone,
            'video_format' => $config->video_format,
            'duration_minutes' => (string) (float) $config->duration_minutes,
            'narration_language' => $config->narration_language,
        ];

        $text = $template;

        foreach ($values as $key => $value) {
            $text = str_replace('{{'.$key.'}}', (string) $value, $text);
        }

        return $text;
    }
}
