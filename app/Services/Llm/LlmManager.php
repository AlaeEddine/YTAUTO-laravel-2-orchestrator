<?php

namespace App\Services\Llm;

use App\Models\LlmProvider;
use App\Services\Llm\Drivers\LlamaCppClient;
use App\Services\Llm\Drivers\OllamaClient;
use App\Services\Llm\Drivers\OpenAiCompatibleClient;

/**
 * Facade over the configured LLM providers. Resolves the provider,
 * dispatches to its driver, applies bounded retries with backoff.
 * Never invents a fallback provider: an unconfigured setup fails
 * explicitly with LlmException.
 */
class LlmManager
{
    public function resolveProvider(?int $providerId = null): ?LlmProvider
    {
        return LlmProvider::resolve($providerId);
    }

    /**
     * Run a chat completion with bounded retry on transport errors.
     *
     * @param  LlmProvider  $provider
     * @param  array  $messages  OpenAI-style messages.
     * @param  bool  $wantJson  Ask for a JSON response when supported.
     * @return LlmResponse
     * @throws LlmException
     */
    public function complete(LlmProvider $provider, array $messages, bool $wantJson = false): LlmResponse
    {
        if (! $provider->isConfigured()) {
            throw new LlmException('LLM provider "'.$provider->name.'" has no base URL configured', ['provider_id' => $provider->id]);
        }

        $client = $this->clientFor($provider);
        $maxAttempts = max(1, (int) config('llm.defaults.max_attempts', 3));
        $attempt = 0;
        $lastException = null;

        while ($attempt < $maxAttempts) {
            $attempt++;
            try {
                return $client->complete($provider, $messages, $wantJson);
            } catch (LlmException $e) {
                $lastException = $e;

                // Only transport-level failures are retried; an HTTP 4xx
                // from the provider (bad model, auth...) will not heal.
                if (! $this->isRetryable($e) || $attempt >= $maxAttempts) {
                    throw $e;
                }

                $this->backoff($attempt);
            }
        }

        throw $lastException ?? new LlmException('LLM completion failed');
    }

    private function clientFor(LlmProvider $provider): object
    {
        return match ($provider->driver) {
            'llamacpp' => new LlamaCppClient(),
            'ollama' => new OllamaClient(),
            'openai_compatible' => new OpenAiCompatibleClient(),
            default => throw new LlmException('Unknown LLM driver "'.$provider->driver.'"', ['provider_id' => $provider->id]),
        };
    }

    private function isRetryable(LlmException $e): bool
    {
        return str_contains($e->getMessage(), 'connection failed')
            || str_contains($e->getMessage(), 'HTTP 5')
            || str_contains($e->getMessage(), 'no completion content');
    }

    private function backoff(int $attempt): void
    {
        $base = (int) config('llm.backoff_base_seconds', 5);
        $max = (int) config('llm.backoff_max_seconds', 60);

        $seconds = min($max, $base * $attempt * $attempt);

        sleep(min(10, max(1, $seconds)));
    }
}
