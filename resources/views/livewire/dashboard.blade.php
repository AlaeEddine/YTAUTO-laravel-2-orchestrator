<div class="page">
    <div class="page__head">
        <h1>Pipeline dashboard</h1>
        <div class="actions">
            <button class="btn {{ $autoEnabled ? 'btn--ok' : 'btn--warn' }}"
                    wire:click="toggleAuto">
                {{ $autoEnabled ? 'Automatic processing: ON' : 'Automatic processing: PAUSED' }}
            </button>
            <button class="btn" wire:click="scanNow">Scan now</button>
        </div>
    </div>

    <div class="cards">
        <div class="card card--{{ $sourceConfigured ? 'ok' : 'warn' }}">
            <div class="card__label">Source records</div>
            <div class="card__value">{{ $sourcePending }}</div>
            <div class="card__note">
                @if ($sourceConfigured)
                    new validated records awaiting the pipeline
                @else
                    not configured - set PIPELINE_SOURCE_TABLE
                @endif
            </div>
        </div>
        <div class="card">
            <div class="card__label">New runs</div>
            <div class="card__value">{{ $counts['new_detected'] }}</div>
            <div class="card__note">detected, awaiting script generation</div>
        </div>
        <div class="card">
            <div class="card__label">In progress</div>
            <div class="card__value">{{ $counts['busy'] }}</div>
            <div class="card__note">script / narration steps running</div>
        </div>
        <div class="card">
            <div class="card__label">Awaiting review</div>
            <div class="card__value">{{ $counts['awaiting_review'] }}</div>
            <div class="card__note">optional manual checkpoint</div>
        </div>
        <div class="card">
            <div class="card__label">Scripts</div>
            <div class="card__value">{{ $counts['scripts'] }}</div>
            <div class="card__note">generated editorial scripts</div>
        </div>
        <div class="card card--ok">
            <div class="card__label">Completed</div>
            <div class="card__value">{{ $counts['completed'] }}</div>
            <div class="card__note">finished narrations registered</div>
        </div>
        <div class="card card--{{ $counts['failed'] > 0 ? 'err' : '' }}">
            <div class="card__label">Failed</div>
            <div class="card__value">{{ $counts['failed'] }}</div>
            <div class="card__note">retryable from their failed step</div>
        </div>
    </div>

    <div class="panel">
        <h2>Integration status</h2>
        <table class="table">
            <tbody>
                <tr>
                    <th>Source records (MySQL, read-only)</th>
                    <td>{{ $sourceConfigured ? 'configured' : 'NOT CONFIGURED' }}</td>
                    <td>{{ $sourceConfigured ? 'table: '.config('sources.table') : 'set PIPELINE_SOURCE_TABLE, then run pipeline:inspect-db' }}</td>
                </tr>
                <tr>
                    <th>LLM provider</th>
                    <td>{{ $llmConfigured ? 'configured' : 'NOT CONFIGURED' }}</td>
                    <td>@if (! $llmConfigured) add one in LLM providers @else default provider active @endif</td>
                </tr>
                <tr>
                    <th>Livliv narration module</th>
                    <td>{{ $narrationConfigured ? 'configured' : 'NOT CONFIGURED' }}</td>
                    <td>@if ($narrationConfigured) {{ config('narration.base_url') }} @else set NARRATION_BASE_URL, verify with pipeline:inspect-narration @endif</td>
                </tr>
            </tbody>
        </table>
    </div>

    <div class="panel">
        <h2>Recent runs</h2>
        @include('livewire.runs._table', ['runs' => $recent])
    </div>
</div>
