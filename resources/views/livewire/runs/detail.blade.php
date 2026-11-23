<div class="page">
    <div class="page__head">
        <h1>Run #{{ $run->id }} &middot; {{ $run->sourceRef() }}</h1>
        <div class="actions">
            @if ($run->status === \App\Enums\PipelineStatus::Failed)
                <button class="btn btn--warn" wire:click="retry">Retry failed step</button>
            @endif
            @if ($run->status === \App\Enums\PipelineStatus::AwaitingReview)
                <button class="btn btn--ok" wire:click="approveAndContinue">Approve &amp; narrate</button>
            @endif
            @if ($run->status->isTerminal() === false && $run->status !== \App\Enums\PipelineStatus::AwaitingReview && $run->script)
                <button class="btn" wire:click="revalidate">Re-validate script</button>
                <button class="btn" wire:click="approveAndContinue">Approve &amp; continue</button>
            @endif
            @if ($run->submission && $run->status === \App\Enums\PipelineStatus::RegisteringAssets)
                <button class="btn" wire:click="registerAssets">Register assets now</button>
            @endif
        </div>
    </div>

    <div class="grid">
        <div class="panel">
            <h2>Status</h2>
            <table class="table">
                <tbody>
                <tr><th>Source</th><td><code>{{ $run->sourceRef() }}</code></td></tr>
                <tr><th>Category</th><td>{{ $run->category ?? '-' }}</td></tr>
                <tr><th>Status</th><td><span class="pill {{ $run->status->cssClass() }}">{{ $run->status->label() }}</span></td></tr>
                <tr><th>Current step</th><td>{{ $run->current_step ?? '-' }}</td></tr>
                <tr><th>Step attempts</th><td>{{ $run->step_attempts }}</td></tr>
                <tr><th>Started</th><td>{{ $run->started_at?->format('Y-m-d H:i') ?? '-' }}</td></tr>
                <tr><th>Completed</th><td>{{ $run->completed_at?->format('Y-m-d H:i') ?? '-' }}</td></tr>
                <tr><th>Editorial config</th><td>{{ $run->editorialConfig?->name ?? '-' }}</td></tr>
                <tr><th>LLM provider</th><td>{{ $run->llm_provider_id ?? '-' }}</td></tr>
                @if ($run->error_message)
                    <tr class="row--err"><th>Error</th><td>{{ $run->error_message }}</td></tr>
                @endif
                </tbody>
            </table>
        </div>

        <div class="panel">
            <h2>Narration submission</h2>
            @if ($run->submission)
                <table class="table">
                    <tbody>
                    <tr><th>External job</th><td><code>{{ $run->submission->external_id }}</code></td></tr>
                    <tr><th>Phase</th><td>{{ $run->submission->phase->value }}</td></tr>
                    <tr><th>Language / voice</th><td>{{ $run->submission->language }} / {{ $run->submission->voice ?: '-' }}</td></tr>
                    <tr><th>Submitted</th><td>{{ $run->submission->submitted_at?->format('Y-m-d H:i') ?? '-' }}</td></tr>
                    @if ($run->submission->error_message)
                        <tr class="row--err"><th>Module error</th><td>{{ $run->submission->error_message }}</td></tr>
                    @endif
                    </tbody>
                </table>
            @else
                <p class="muted">No narration submitted yet.</p>
            @endif
        </div>
    </div>

    <div class="panel">
        <div class="panel__head">
            <h2>Generated script</h2>
            @if ($run->script && ! $editing)
                <button class="btn btn--sm" wire:click="startEditing">Edit</button>
            @endif
        </div>

        @if ($run->script)
            @if ($editing)
                <div class="form">
                    <label>Title</label>
                    <input type="text" wire:model="scriptTitle">
                    <label>Narration script</label>
                    <textarea class="textarea" rows="16" wire:model="scriptBody"></textarea>
                    <div class="actions">
                        <button class="btn btn--ok" wire:click="saveScript">Save</button>
                        <button class="btn" wire:click="cancelEditing">Cancel</button>
                    </div>
                </div>
            @else
                <table class="table">
                    <tbody>
                    <tr><th>Title</th><td>{{ $run->script->title }}</td></tr>
                    <tr><th>Language / format</th><td>{{ $run->script->language }} / {{ $run->script->output_format }}</td></tr>
                    <tr><th>Review</th><td>{{ $run->script->review_status->value }}{{ $run->script->edited_manually ? ' (edited manually)' : '' }}</td></tr>
                    <tr><th>Validation</th><td>
                        @if (($run->script->validation_report['passed'] ?? false))
                            <span class="pill pill--done">passed ({{ $run->script->validation_report['word_count'] ?? '?' }} words)</span>
                        @else
                            <span class="pill pill--fail">failed</span>
                        @endif
                    </td></tr>
                    </tbody>
                </table>
                <pre class="script">{{ $run->script->body }}</pre>
            @endif
        @else
            <p class="muted">No script generated yet.</p>
        @endif
    </div>

    <div class="panel">
        <h2>Narration assets</h2>
        @forelse ($run->assets as $asset)
            <div class="asset">
                <div>
                    <strong>{{ strtoupper(pathinfo($asset->path, PATHINFO_EXTENSION) ?: 'AUDIO') }}</strong>
                    {{ number_format((float) ($asset->size_bytes / 1048576), 2) }} MB &middot;
                    {{ $asset->mime_type }} &middot;
                    registered {{ $asset->registered_at?->diffForHumans() }}
                </div>
                @if (str_starts_with((string) $asset->mime_type, 'audio'))
                    <audio controls preload="none" src="{{ $asset->streamUrl() }}"></audio>
                @endif
                <a class="btn btn--sm" href="{{ $asset->streamUrl() }}" target="_blank">Download</a>
            </div>
        @empty
            <p class="muted">No narration assets registered yet.</p>
        @endforelse
    </div>

    <div class="panel">
        <h2>Execution history</h2>
        <table class="table">
            <thead>
            <tr><th>When</th><th>Step</th><th>Status</th><th>Message</th></tr>
            </thead>
            <tbody>
            @forelse ($events as $event)
                <tr class="{{ $event->level === 'error' ? 'row--err' : '' }}">
                    <td class="muted">{{ $event->created_at?->format('H:i:s') }}</td>
                    <td>{{ $event->step }}</td>
                    <td>{{ $event->status }}</td>
                    <td>{{ \Illuminate\Support\Str::limit($event->message, 140) }}</td>
                </tr>
            @empty
                <tr><td colspan="4" class="muted">No events recorded.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
