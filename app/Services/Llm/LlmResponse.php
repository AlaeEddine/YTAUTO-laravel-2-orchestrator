<?php

namespace App\Services\Llm;

use App\Models\LlmProvider;

/**
 * One LLM completion result: the raw text plus generation metadata.
 */
class LlmResponse
{
    public function __construct(
        public readonly string $content,
        public readonly array $metadata = [],
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            content: (string) ($data['content'] ?? ''),
            metadata: (array) ($data['metadata'] ?? []),
        );
    }

    public function toArray(): array
    {
        return ['content' => $this->content, 'metadata' => $this->metadata];
    }
}
