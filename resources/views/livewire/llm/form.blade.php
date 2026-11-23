<div class="page">
    <div class="page__head">
        <h1>{{ $provider !== null ? 'Edit LLM provider' : 'New LLM provider' }}</h1>
        <div class="actions"><a class="btn" href="{{ route('llm.index') }}">Back</a></div>
    </div>

    <div class="panel">
        <div class="form">
            <label>Name</label>
            <input type="text" wire:model="name" placeholder="Local llama.cpp server">

            <label>Driver</label>
            <select wire:model="driver">
                @foreach ($drivers as $driver)
                    <option value="{{ $driver }}">{{ $driver }}</option>
                @endforeach
            </select>

            <label>Base URL</label>
            <input type="text" wire:model="baseUrl" placeholder="http://127.0.0.1:8080  (llama.cpp appends /v1 automatically)">

            <label>API key (leave empty to keep the stored one; never displayed back)</label>
            <input type="password" wire:model="apiKey" autocomplete="new-password" placeholder="">

            <label>Model</label>
            <input type="text" wire:model="model" placeholder="mistral-7b-instruct">

            <div class="grid grid--tight">
                <div>
                    <label>Temperature</label>
                    <input type="number" step="0.1" min="0" max="2" wire:model="temperature">
                </div>
                <div>
                    <label>Max tokens</label>
                    <input type="number" min="64" max="32768" wire:model="maxTokens">
                </div>
            </div>

            <div class="grid grid--tight">
                <div>
                    <label>Request timeout (seconds)</label>
                    <input type="number" min="10" max="600" wire:model="timeoutSeconds">
                </div>
                <div>
                    <label class="check" style="margin-top:28px">
                        <input type="checkbox" wire:model="supportsResponseFormat">
                        Server supports response_format (JSON mode)
                    </label>
                </div>
            </div>

            <label class="check"><input type="checkbox" wire:model="isDefault"> Default provider</label>
            <label class="check"><input type="checkbox" wire:model="isActive"> Active</label>

            <button class="btn btn--ok" wire:click="save">Save provider</button>
        </div>
    </div>
</div>
