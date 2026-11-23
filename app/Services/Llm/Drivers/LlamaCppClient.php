<?php

namespace App\Services\Llm\Drivers;

/**
 * llama.cpp llama-server driver (the seeded default provider).
 *
 * llama-server exposes an OpenAI-compatible /v1/chat/completions endpoint,
 * so this driver reuses the OpenAI-compatible implementation after
 * normalizing the base URL to end with /v1.
 */
class LlamaCppClient extends OpenAiCompatibleClient
{
    /**
     * llama-server convention: http://host:port/v1/chat/completions.
     * Accepts base URLs with or without the trailing /v1.
     */
    public static function normalizeBaseUrl(string $baseUrl): string
    {
        $base = rtrim(trim($baseUrl), '/');

        if (! str_ends_with($base, '/v1')) {
            $base .= '/v1';
        }

        return $base;
    }
}
