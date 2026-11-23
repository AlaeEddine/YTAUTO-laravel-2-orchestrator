<div class="page">
    <div class="page__head">
        <h1>Pipeline runs</h1>
        <div class="actions">
            @foreach (['all', 'new', 'busy', 'review', 'completed', 'failed'] as $f)
                <button class="btn btn--sm {{ $filter === $f ? 'btn--active' : '' }}"
                        wire:click="$set('filter', '{{ $f }}')">{{ ucfirst($f) }}</button>
            @endforeach
        </div>
    </div>

    <div class="panel">
        @include('livewire.runs._table', ['runs' => $runs])
        <div class="pagination">
            {{ $runs->links() }}
        </div>
    </div>
</div>
