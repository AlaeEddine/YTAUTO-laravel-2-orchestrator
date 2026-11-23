<?php

namespace App\Livewire\Editorial;

use App\Models\EditorialConfig;
use Livewire\Component;

class EditorialConfigForm extends Component
{
    public ?EditorialConfig $config = null;

    public string $name = '';
    public string $slug = '';
    public string $category = 'default';
    public string $language = 'fr';
    public string $audience = 'general audience';
    public string $tone = 'professional';
    public string $videoFormat = 'short_video';
    public float $durationMinutes = 1.5;
    public string $templateFile = '';
    public string $template = '';
    public string $narrationLanguage = 'fr-FR';
    public string $narrationVoice = '';
    public bool $isDefault = false;
    public bool $isActive = true;

    public function mount(?int $id = null): void
    {
        if ($id !== null) {
            $this->config = EditorialConfig::findOrFail($id);

            $this->name = (string) $this->config->name;
            $this->slug = (string) $this->config->slug;
            $this->category = (string) $this->config->category;
            $this->language = (string) $this->config->language;
            $this->audience = (string) $this->config->audience;
            $this->tone = (string) $this->config->tone;
            $this->videoFormat = (string) $this->config->video_format;
            $this->durationMinutes = (float) $this->config->duration_minutes;
            $this->templateFile = (string) ($this->config->template_file ?? '');
            $this->template = (string) ($this->config->template ?? '');
            $this->narrationLanguage = (string) $this->config->narration_language;
            $this->narrationVoice = (string) ($this->config->narration_voice ?? '');
            $this->isDefault = (bool) $this->config->is_default;
            $this->isActive = (bool) $this->config->is_active;
        }
    }

    public function save(): void
    {
        $validated = $this->validate([
            'name' => 'required|string|max:128',
            'slug' => 'required|string|max:64|regex:/^[a-z0-9_-]+$/',
            'category' => 'required|string|max:64',
            'language' => 'required|string|max:12',
            'audience' => 'required|string|max:128',
            'tone' => 'required|string|max:64',
            'videoFormat' => 'required|string|max:64',
            'durationMinutes' => 'numeric|min:0.2|max:30',
            'templateFile' => 'nullable|string|max:128',
            'template' => 'nullable|string',
            'narrationLanguage' => 'required|string|max:12',
            'narrationVoice' => 'nullable|string|max:64',
        ]);

        $data = [
            'name' => $this->name,
            'slug' => $this->slug,
            'category' => $this->category,
            'language' => $this->language,
            'audience' => $this->audience,
            'tone' => $this->tone,
            'video_format' => $this->videoFormat,
            'duration_minutes' => $this->durationMinutes,
            'template_file' => $this->templateFile !== '' ? $this->templateFile : null,
            'template' => trim($this->template) !== '' ? $this->template : null,
            'narration_language' => $this->narrationLanguage,
            'narration_voice' => $this->narrationVoice !== '' ? $this->narrationVoice : null,
            'is_active' => $this->isActive,
        ];

        if ($this->config !== null) {
            $this->config->update($data + ($this->isDefault ? ['is_default' => true] : []));
        } else {
            $this->config = EditorialConfig::create($data + ['is_default' => $this->isDefault]);
        }

        if ($this->isDefault) {
            EditorialConfig::where('id', '!=', $this->config->id)->update(['is_default' => false]);
        }

        session()->flash('status', 'Editorial configuration saved.');
    }

    public function render(): \Illuminate\View\View
    {
        return view('livewire.editorial.form', [
            'templateFiles' => app(\App\Services\Editorial\TemplateLoader::class)->listFiles(),
        ]);
    }
}
