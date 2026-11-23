<div class="page">
    <div class="page__head">
        <h1>Processing history</h1>
        <div class="actions">
            @foreach (['all', 'info', 'warning', 'error'] as $l)
                <button class="btn btn--sm {{ $level === $l ? 'btn--active' : '' }}"
                        wire:click="$set('level', '{{ $l }}')">{{ ucfirst($l) }}</button>
            @endforeach
        </div>
    </div>

    <div class="panel">
        <table class="table">
            <thead>
            <tr><th>When</th><th>Run</th><th>Step</th><th>Status</th><th>Message</th></tr>
            </thead>
            <tbody>
            @forelse ($events as $event)
                <tr class="{{ $event->level === 'error' ? 'row--err' : ($event->level === 'warning' ? 'row--warn' : '') }}">
                    <td class="muted">{{ $event->created_at?->format('Y-m-d H:i:s') }}</td>
                    <td>@if ($event->run_id)<a href="{{ route('runs.show', $event->run_id) }}">#{{ $event->run_id }}</a>@else -@endif</td>
                    <td>{{ $event->step }}</td>
                    <td>{{ $event->status }}</td>
                    <td>{{ \Illuminate\Support\Str::limit($event->message, 160) }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="muted">No history yet.</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="pagination">{{ $events->links() }}</div>
    </div>
</div>
