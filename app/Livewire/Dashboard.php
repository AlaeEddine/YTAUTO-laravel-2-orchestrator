<?php

namespace App\Livewire;

use App\Contracts\NarrationGateway;
use App\Contracts\SourceReader;
use App\Enums\PipelineStatus;
use App\Jobs\ScanSourcesJob;
use App\Models\LlmProvider;
use App\Models\PipelineRun;
use App\Models\ProcessingSetting;
use Livewire\Component;

class Dashboard extends Component
{
    public bool $autoEnabled;

    public function mount(): void
    {
        $this->autoEnabled = ProcessingSetting::current()->auto_enabled;
    }

    public function toggleAuto(): void
    {
        $settings = ProcessingSetting::current();
        $settings->forceFill(['auto_enabled' => ! $settings->auto_enabled])->save();
        $this->autoEnabled = $settings->auto_enabled;
    }

    public function scanNow(): void
    {
        dispatch(new ScanSourcesJob(true));
        session()->flash('status', 'Manual scan dispatched - runs will appear below.');
    }

    public function render(): \Illuminate\View\View
    {
        $settings = ProcessingSetting::current();

        $counts = [
            'new_detected' => PipelineRun::where('status', PipelineStatus::Pending)->count(),
            'busy' => PipelineRun::busy()->count(),
            'scripts' => \App\Models\GeneratedScript::count(),
            'awaiting_review' => PipelineRun::where('status', PipelineStatus::AwaitingReview)->count(),
            'completed' => PipelineRun::where('status', PipelineStatus::Completed)->count(),
            'failed' => PipelineRun::where('status', PipelineStatus::Failed)->count(),
        ];

        return view('livewire.dashboard', [
            'counts' => $counts,
            'settings' => $settings,
            'sourceConfigured' => app(SourceReader::class)->isConfigured(),
            'sourcePending' => app(SourceReader::class)->countNewValidated(),
            'narrationConfigured' => app(NarrationGateway::class)->isConfigured(),
            'llmConfigured' => LlmProvider::where('is_active', true)->where('is_default', true)->exists() || LlmProvider::where('is_active', true)->exists(),
            'recent' => PipelineRun::latest('id')->limit(8)->get(),
        ]);
    }
}
