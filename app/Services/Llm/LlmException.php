<?php

namespace App\Services\Llm;

use RuntimeException;

/**
 * LLM generation failure: transport error, unusable response, or structured
 * output that could not be parsed/repaired. Carries provider context.
 */
class LlmException extends RuntimeException
{
    public ?array $providerContext;

    public function __construct(string $message, ?array $providerContext = [])
    {
        parent::__construct($message);

        $this->providerContext = $providerContext;
    }
}
