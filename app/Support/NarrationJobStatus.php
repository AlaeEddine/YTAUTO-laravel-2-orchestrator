<?php

namespace App\Support;

use App\Enums\NarrationPhase;

/**
 * Status of a narration job as reported by the Livliv module,
 * already mapped onto our NarrationPhase vocabulary.
 */
class NarrationJobStatus
{
    public function __construct(
        public readonly NarrationPhase $phase,
        public readonly string $rawStatus = '',
        public readonly ?string $error = null,
        public readonly array $payload = [],
    ) {}

    public function isCompleted(): bool
    {
        return $this->phase === NarrationPhase::Completed;
    }

    public function isFailed(): bool
    {
        return $this->phase === NarrationPhase::Failed;
    }

    public function isGenerating(): bool
    {
        return in_array($this->phase, [NarrationPhase::Pending, NarrationPhase::Generating, NarrationPhase::Unknown], true);
    }
}
