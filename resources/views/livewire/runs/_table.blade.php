<table class="table table--runs">
    <thead>
    <tr>
        <th>#</th>
        <th>Source</th>
        <th>Title / script</th>
        <th>Status</th>
        <th>Step</th>
        <th>Updated</th>
        <th></th>
    </tr>
    </thead>
    <tbody>
    @forelse ($runs as $run)
        <tr>
            <td>{{ $run->id }}</td>
            <td><code>{{ $run->sourceRef() }}</code></td>
            <td>
                @if ($run->script)
                    {{ \Illuminate\Support\Str::limit($run->script->title, 48) }}
                @else
                    <span class="muted">-</span>
                @endif
            </td>
            <td><span class="pill {{ $run->status->cssClass() }}">{{ $run->status->label() }}</span></td>
            <td><span class="muted">{{ $run->current_step ?? '-' }}</span></td>
            <td><span class="muted">{{ $run->step_updated_at?->diffForHumans() ?? $run->created_at->diffForHumans() }}</span></td>
            <td><a class="btn btn--sm" href="{{ route('runs.show', $run) }}">Open</a></td>
        </tr>
    @empty
        <tr><td colspan="7" class="muted">No runs yet.</td></tr>
    @endforelse
    </tbody>
</table>
