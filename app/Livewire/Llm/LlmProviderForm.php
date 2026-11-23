<?php

namespace App\Livewire\Llm;

use App\Models\LlmProvider;
use Livewire\Component;

class LlmProviderForm extends Component
{
    public ?LlmProvider $provider = null;

    public string $name = '';
    public string $driver = 'llamacpp';
    public string $baseUrl = '';
    public string $apiKey = '';
    public string $model = '';
    public bool $isDefault = false;
    public bool $isActive = true;

    /** Generation parameters (bounded). */
    public float $temperature = 0.7;
    public int $maxTokens = 2048;
    public int $timeoutSeconds = 120;
    public bool $supportsResponseFormat = true;

    public function mount(?int $id = null): void
    {
        if ($id !== null) {
            $this->provider = LlmProvider::findOrFail($id);

            $this->name = (string) $this->provider->name;
            $this->driver = (string) $this->provider->driver;
            $this->baseUrl = (string) ($this->provider->base_url ?? '');
            $this->model = (string) ($this->provider->model ?? '');
            $this->isDefault = (bool) $this->provider->is_default;
            $this->isActive = (bool) $this->provider->is_active;

            $params = (array) ($this->provider->params ?? []);
            $this->temperature = (float) ($params['temperature'] ?? 0.7);
            $this->maxTokens = (int) ($params['max_tokens'] ?? 2048);
            $this->timeoutSeconds = (int) ($params['timeout_seconds'] ?? 120);
            $this->supportsResponseFormat = (bool) ($params['supports_response_format'] ?? true);
        }
    }

    public function save(): void
    {
        $this->validate([
            'name' => 'required|string|max:128',
            'driver' => 'required|in:'.implode(',', LlmProvider::DRIVERS),
            'baseUrl' => 'required|string|max:255|starts_with:http://,https://',
            'apiKey' => 'nullable|string|max:512',
            'model' => 'required|string|max:128',
            'temperature' => 'numeric|min:0|max:2',
            'maxTokens' => 'integer|min:64|max:32768',
            'timeoutSeconds' => 'integer|min:10|max:600',
        ]);

        $data = [
            'name' => $this->name,
            'driver' => $this->driver,
            'base_url' => trim($this->baseUrl),
            'model' => $this->model,
            'is_active' => $this->isActive,
            'params' => [
                'temperature' => $this->temperature,
                'max_tokens' => $this->maxTokens,
                'timeout_seconds' => $this->timeoutSeconds,
                'supports_response_format' => $this->supportsResponseFormat,
            ],
        ];

        // The API key is stored only when a new one is entered here;
        // the form never displays the stored key.
        if (trim($this->apiKey) !== '') {
            $data['api_key'] = trim($this->apiKey);
        }

        if ($this->provider !== null) {
            $this->provider->update($data);
        } else {
            $this->provider = LlmProvider::create($data);
        }

        if ($this->isDefault) {
            LlmProvider::query()->update(['is_default' => false]);
            $this->provider->forceFill(['is_default' => true])->save();
        }

        session()->flash('status', 'LLM provider saved.');
    }

    public function render(): \Illuminate\View\View
    {
        return view('livewire.llm.form', [
            'drivers' => LlmProvider::DRIVERS,
        ]);
    }
}
