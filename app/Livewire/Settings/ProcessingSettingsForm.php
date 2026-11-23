<?php

namespace App\Livewire\Settings;

use App\Models\ProcessingSetting;
use Livewire\Component;

class ProcessingSettingsForm extends Component
{
    public bool $autoEnabled;
    public int $frequencyMinutes;
    public int $batchSize;
    public bool $reviewRequired;
    public int $scriptMaxAttempts;
    public int $narrationSubmitMaxAttempts;
    public int $pollIntervalSeconds;
    public int $maxPollMinutes;
    public int $stallMinutes;

    public function mount(): void
    {
        $s = ProcessingSetting::current();

        $this->autoEnabled = $s->auto_enabled;
        $this->frequencyMinutes = $s->frequency_minutes;
        $this->batchSize = $s->batch_size;
        $this->reviewRequired = $s->review_required;
        $this->scriptMaxAttempts = $s->script_max_attempts;
        $this->narrationSubmitMaxAttempts = $s->narration_submit_max_attempts;
        $this->pollIntervalSeconds = $s->poll_interval_seconds;
        $this->maxPollMinutes = $s->max_poll_minutes;
        $this->stallMinutes = $s->stall_minutes;
    }

    public function rules(): array
    {
        return [
            'frequencyMinutes' => 'integer|min:1|max:1440',
            'batchSize' => 'integer|min:1|max:200',
            'scriptMaxAttempts' => 'integer|min:1|max:10',
            'narrationSubmitMaxAttempts' => 'integer|min:1|max:10',
            'pollIntervalSeconds' => 'integer|min:5|max:3600',
            'maxPollMinutes' => 'integer|min:1|max:1440',
            'stallMinutes' => 'integer|min:5|max:720',
        ];
    }

    public function save(): void
    {
        $this->validate();

        ProcessingSetting::current()->forceFill([
            'auto_enabled' => $this->autoEnabled,
            'frequency_minutes' => $this->frequencyMinutes,
            'batch_size' => $this->batchSize,
            'review_required' => $this->reviewRequired,
            'script_max_attempts' => $this->scriptMaxAttempts,
            'narration_submit_max_attempts' => $this->narrationSubmitMaxAttempts,
            'poll_interval_seconds' => $this->pollIntervalSeconds,
            'max_poll_minutes' => $this->maxPollMinutes,
            'stall_minutes' => $this->stallMinutes,
        ])->save();

        session()->flash('status', 'Processing settings saved.');
    }

    public function render(): \Illuminate\View\View
    {
        return view('livewire.settings.form', [
            'lastScan' => ProcessingSetting::current()->last_scan_result,
            'lastScanAt' => ProcessingSetting::current()->last_scan_at,
        ]);
    }
}
