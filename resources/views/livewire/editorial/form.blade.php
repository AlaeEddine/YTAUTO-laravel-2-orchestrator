<div class="page">
    <div class="page__head">
        <h1>{{ $config !== null ? 'Edit editorial configuration' : 'New editorial configuration' }}</h1>
        <div class="actions">
            <a class="btn" href="{{ route('editorial.index') }}">Back</a>
        </div>
    </div>

    <div class="panel">
        <div class="form">
            <label>Name</label>
            <input type="text" wire:model="name" placeholder="Job offer - French, short video">

            <label>Slug (letters, digits, - and _)</label>
            <input type="text" wire:model="slug" placeholder="job_offer_fr">

            <div class="grid grid--tight">
                <div>
                    <label>Content category (source match)</label>
                    <input type="text" wire:model="category" placeholder="job_offer">
                </div>
                <div>
                    <label>Script language</label>
                    <input type="text" wire:model="language" placeholder="fr">
                </div>
            </div>

            <div class="grid grid--tight">
                <div>
                    <label>Audience</label>
                    <input type="text" wire:model="audience" placeholder="job seekers, general audience">
                </div>
                <div>
                    <label>Tone</label>
                    <input type="text" wire:model="tone" placeholder="professional, dynamic">
                </div>
            </div>

            <div class="grid grid--tight">
                <div>
                    <label>Video format</label>
                    <input type="text" wire:model="videoFormat" placeholder="short_video">
                </div>
                <div>
                    <label>Target duration (minutes)</label>
                    <input type="number" step="0.1" min="0.2" max="30" wire:model="durationMinutes">
                </div>
            </div>

            <div class="grid grid--tight">
                <div>
                    <label>Template file (from resources/editorial-templates)</label>
                    <input type="text" wire:model="templateFile" placeholder="job_offer_fr_v1.txt" list="templateFiles">
                    <datalist id="templateFiles">
                        @foreach ($templateFiles as $file)
                            <option value="{{ $file }}"></option>
                        @endforeach
                    </datalist>
                </div>
                <div>
                    <label>Narration language (sent to the module)</label>
                    <input type="text" wire:model="narrationLanguage" placeholder="fr-FR">
                </div>
            </div>

            <label>Narration voice (optional)</label>
            <input type="text" wire:model="narrationVoice">

            <label>Inline template override (leave empty to use the file above)</label>
            <textarea class="textarea" rows="10" wire:model="template"
                      placeholder="Paste a full prompt template to override the file without a deployment"></textarea>

            <label class="check"><input type="checkbox" wire:model="isDefault"> Default configuration (used when no category matches)</label>
            <label class="check"><input type="checkbox" wire:model="isActive"> Active</label>

            <button class="btn btn--ok" wire:click="save">Save configuration</button>
        </div>
    </div>
</div>
