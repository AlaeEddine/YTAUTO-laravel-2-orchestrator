<?php

namespace App\Livewire\Llm;

use App\Models\LlmProvider;
use Livewire\Component;
use Livewire\WithPagination;

class LlmProvidersList extends Component
{
    use WithPagination;

    public function makeDefault(int $id): void
    {
        $provider = LlmProvider::find($id);

        if ($provider !== null) {
            LlmProvider::query()->update(['is_default' => false]);
            $provider->forceFill(['is_default' => true])->save();
            session()->flash('status', 'Default LLM provider set to "'.$provider->name.'".');
        }
    }

    public function toggleActive(int $id): void
    {
        $provider = LlmProvider::find($id);

        if ($provider !== null) {
            $provider->forceFill(['is_active' => ! $provider->is_active])->save();
        }
    }

    public function delete(int $id): void
    {
        $provider = LlmProvider::find($id);

        if ($provider !== null && ! $provider->is_default) {
            $provider->delete();
            session()->flash('status', 'LLM provider deleted.');
        } else {
            session()->flash('error', 'The default provider cannot be deleted.');
        }
    }

    public function render(): \Illuminate\View\View
    {
        return view('livewire.llm.list', [
            'providers' => LlmProvider::orderByDesc('is_default')->orderBy('name')->get(),
            'drivers' => LlmProvider::DRIVERS,
        ]);
    }
}
