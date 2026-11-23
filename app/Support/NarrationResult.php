<?php

namespace App\Support;

/**
 * Finished narration fetched from the Livliv module:
 * raw audio bytes plus whatever narration metadata the module returns.
 */
class NarrationResult
{
    public function __construct(
        public readonly ?string $audio,
        public readonly ?string $mimeType,
        public readonly ?string $audioUrl,
        public readonly array $metadata,
        public readonly ?string $video = null,
        public readonly ?string $videoMimeType = null,
        public readonly ?string $videoUrl = null,
    ) {}

    public function hasAudio(): bool
    {
        return $this->audio !== null && $this->audio !== '';
    }

    public function hasVideo(): bool
    {
        return $this->video !== null && $this->video !== '';
    }
}
