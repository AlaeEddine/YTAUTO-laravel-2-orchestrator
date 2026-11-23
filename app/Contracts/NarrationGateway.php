<?php

namespace App\Contracts;

use App\Support\NarrationJobStatus;
use App\Support\NarrationResult;

interface NarrationGateway
{
    /**
     * Submit a narration script to the Livliv narration module.
     * The module owns LLM text -> local TTS (Realistic-Air / Habibi) -> playback -> lip sync.
     *
     * @return string External narration job id.
     * @throws \App\Integration\Exceptions\NarrationIntegrationException
     */
    public function submit(
        string $script,
        string $language,
        ?string $voice,
        array $meta = [],
    ): string;

    /**
     * Poll the narration module for a job's current phase.
     */
    public function status(string $externalId): NarrationJobStatus;

    /**
     * Fetch the finished narration: audio bytes + narration metadata.
     * Only meaningful once status() reports completed.
     */
    public function fetch(string $externalId): NarrationResult;

    /** True when the integration is configured (base URL, auth...). */
    public function isConfigured(): bool;

    /** Probe the module (auth, base URL reachability). */
    public function probe(): array;
}
