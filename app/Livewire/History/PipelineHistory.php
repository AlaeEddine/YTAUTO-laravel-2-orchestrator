<?php

namespace App\Livewire\History;

use App\Models\PipelineEvent;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class PipelineHistory extends Component
{
    use WithPagination;

    #[Url]
    public string $level = 'all';

    public function updatedLevel(): void
    {
        $this->resetPage();
    }

    public function render(): \Illuminate\View\View
    {
        $events = PipelineEvent::query()
            ->latest('id')
            ->when($this->level !== 'all', fn ($q) => $q->where('level', $this->level));

        return view('livewire.history.list', [
            'events' => $events->paginate(30),
        ]);
    }
}
