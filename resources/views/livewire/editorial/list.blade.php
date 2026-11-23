<div class="page">
    <div class="page__head">
        <h1>Editorial configurations</h1>
        <div class="actions">
            <a class="btn btn--ok" href="{{ route('editorial.form') }}">New configuration</a>
        </div>
    </div>

    <div class="panel">
        <table class="table">
            <thead>
            <tr><th>Name</th><th>Category</th><th>Language</th><th>Tone</th><th>Format</th><th>Duration</th><th>Template</th><th></th></tr>
            </thead>
            <tbody>
            @forelse ($configs as $config)
                <tr>
                    <td>{{ $config->name }} @if ($config->is_default)<span class="pill pill--done">default</span>@endif</td>
                    <td>{{ $config->category }}</td>
                    <td>{{ $config->language }}</td>
                    <td>{{ $config->tone }}</td>
                    <td>{{ $config->video_format }}</td>
                    <td>{{ $config->duration_minutes }} min</td>
                    <td>{{ $config->template_file ?? '(inline)' }}</td>
                    <td>
                        <a class="btn btn--sm" href="{{ route('editorial.form', ['id' => $config->id]) }}">Edit</a>
                        @unless ($config->is_default)
                            <button class="btn btn--sm btn--danger" wire:click="delete({{ $config->id }})"
                                    onclick="return confirm('Delete this editorial configuration?')">Delete</button>
                        @endunless
                    </td>
                </tr>
            @empty
                <tr><td colspan="8" class="muted">No editorial configurations. Seed or create one.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <div class="panel">
        <h2>Template files on disk (resources/editorial-templates)</h2>
        <ul class="list">
            @forelse ($templateFiles as $file)
                <li><code>{{ $file }}</code></li>
            @empty
                <li class="muted">No template files found.</li>
            @endforelse
        </ul>
    </div>
</div>
