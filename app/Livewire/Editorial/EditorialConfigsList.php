<?php

namespace App\Livewire\Editorial;

use App\Models\EditorialConfig;
use Livewire\Component;
use Livewire\WithPagination;

class EditorialConfigsList extends Component
{
    use WithPagination;

    public function delete(int $id): void
    {
        $config = EditorialConfig::find($id);

        if ($config !== null && ! $config->is_default) {
            $config->delete();
            session()->flash('status', 'Editorial configuration deleted.');
        } else {
            session()->flash('error', 'Default configuration cannot be deleted.');
        }
    }

    public function render(): \Illuminate\View\View
    {
        return view('livewire.editorial.list', [
            'configs' => EditorialConfig::orderBy('is_default', 'desc')->orderBy('name')->paginate(20),
            'templateFiles' => app(\App\Services\Editorial\TemplateLoader::class)->listFiles(),
        ]);
    }
}
