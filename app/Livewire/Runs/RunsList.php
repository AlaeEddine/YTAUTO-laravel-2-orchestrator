<?php

namespace App\Livewire\Runs;

use App\Enums\PipelineStatus;
use App\Models\PipelineRun;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class RunsList extends Component
{
    use WithPagination;

    #[Url]
    public string $filter = 'all';

    public function updatedFilter(): void
    {
        $this->resetPage();
    }

    public function render(): \Illuminate\View\View
    {
        $query = PipelineRun::with('script')->latest('id');

        $query->when(match ($this->filter) {
            'new' => fn ($q) => $q->where('status', PipelineStatus::Pending),
            'busy' => fn ($q) => $q->whereIn('status', PipelineStatus::busyStatuses()),
            'review' => fn ($q) => $q->where('status', PipelineStatus::AwaitingReview),
            'completed' => fn ($q) => $q->where('status', PipelineStatus::Completed),
            'failed' => fn ($q) => $q->where('status', PipelineStatus::Failed),
            default => null,
        });

        return view('livewire.runs.list', [
            'runs' => $query->paginate(20),
        ]);
    }
}
