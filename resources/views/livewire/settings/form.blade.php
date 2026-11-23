<div class="page">
    <div class="page__head"><h1>Processing settings</h1></div>

    <div class="grid">
        <div class="panel">
            <h2>Automatic processing</h2>
            <div class="form">
                <label class="check">
                    <input type="checkbox" wire:model="autoEnabled">
                    Automatic processing enabled (the scheduler scans for new
                    validated records and drives the whole pipeline)
                </label>

                <label>Scan frequency (minutes)</label>
                <input type="number" min="1" max="1440" wire:model="frequencyMinutes">

                <label>Batch size (records per scan)</label>
                <input type="number" min="1" max="200" wire:model="batchSize">

                <label class="check">
                    <input type="checkbox" wire:model="reviewRequired">
                    Require manual review of every script before narration
                    (off by default - the pipeline runs unattended)
                </label>

                <button class="btn btn--ok" wire:click="save">Save settings</button>
            </div>
        </div>

        <div class="panel">
            <h2>Reliability limits</h2>
            <div class="form">
                <label>Script generation - max attempts</label>
                <input type="number" min="1" max="10" wire:model="scriptMaxAttempts">

                <label>Narration submission - max attempts</label>
                <input type="number" min="1" max="10" wire:model="narrationSubmitMaxAttempts">

                <label>Narration poll interval (seconds)</label>
                <input type="number" min="5" max="3600" wire:model="pollIntervalSeconds">

                <label>Maximum narration generation window (minutes)</label>
                <input type="number" min="1" max="1440" wire:model="maxPollMinutes">

                <label>Stalled-step watchdog threshold (minutes)</label>
                <input type="number" min="5" max="720" wire:model="stallMinutes">
            </div>
        </div>
    </div>

    <div class="panel">
        <h2>Last scan</h2>
        @if ($lastScanAt)
            <table class="table">
                <tbody>
                <tr><th>At</th><td>{{ $lastScanAt->format('Y-m-d H:i') }}</td></tr>
                <tr><th>Result</th><td><code>{{ json_encode($lastScan) }}</code></td></tr>
                </tbody>
            </table>
        @else
            <p class="muted">No scan executed yet.</p>
        @endif
    </div>
</div>
