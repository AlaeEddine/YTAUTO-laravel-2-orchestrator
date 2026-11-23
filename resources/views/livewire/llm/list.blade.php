<div class="page">
    <div class="page__head">
        <h1>LLM providers</h1>
        <div class="actions">
            <a class="btn btn--ok" href="{{ route('llm.form') }}">New provider</a>
        </div>
    </div>

    <div class="panel">
        <table class="table">
            <thead>
            <tr><th>Name</th><th>Driver</th><th>Base URL</th><th>Model</th><th>Status</th><th></th></tr>
            </thead>
            <tbody>
            @forelse ($providers as $provider)
                <tr>
                    <td>{{ $provider->name }} @if ($provider->is_default)<span class="pill pill--done">default</span>@endif</td>
                    <td>{{ $provider->driver }}</td>
                    <td><code>{{ $provider->base_url ?: '-' }}</code></td>
                    <td>{{ $provider->model ?: '-' }}</td>
                    <td>{{ $provider->is_active ? 'active' : 'disabled' }}</td>
                    <td>
                        <a class="btn btn--sm" href="{{ route('llm.form', ['id' => $provider->id]) }}">Edit</a>
                        <button class="btn btn--sm" wire:click="makeDefault({{ $provider->id }})">Default</button>
                        <button class="btn btn--sm" wire:click="toggleActive({{ $provider->id }})">
                            {{ $provider->is_active ? 'Disable' : 'Enable' }}
                        </button>
                        @unless ($provider->is_default)
                            <button class="btn btn--sm btn--danger" wire:click="delete({{ $provider->id }})"
                                    onclick="return confirm('Delete this LLM provider?')">Delete</button>
                        @endunless
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="muted">No LLM providers configured.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <div class="panel">
        <h2>Available drivers</h2>
        <ul class="list">
            <li><code>llamacpp</code> - local llama.cpp llama-server (OpenAI-compatible /v1) - seeded default</li>
            <li><code>openai_compatible</code> - any OpenAI-style API (OpenAI, Mistral, Groq, DeepSeek, vLLM, LM Studio)</li>
            <li><code>ollama</code> - local Ollama daemon (native JSON output mode)</li>
        </ul>
    </div>
</div>
