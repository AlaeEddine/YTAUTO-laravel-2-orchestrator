<?php

namespace App\Services\Llm\Drivers;

use App\Models\LlmProvider;
use App\Services\Llm\LlmException;
use App\Services\Llm\LlmResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * OpenAI-compatible chat-completions driver. Covers OpenAI, Mistral,
 * Groq, DeepSeek, vLLM, LM Studio, and llama.cpp's llama-server
 * (which exposes an OpenAI-style /v1/chat/completions route).
 */
class OpenAiCompatibleClient
{
    public function complete(LlmProvider $provider, array $messages, bool $wantJson): LlmResponse
    {
        $params = $provider->generationParams();

        // llama.cpp's llama-server exposes /v1/chat/completions: normalize
        // its base URL (with or without a trailing /v1). Other drivers use
        // the base URL exactly as configured.
        $base = rtrim((string) $provider->base_url, '/');

        if ($provider->driver === 'llamacpp') {
            $base = LlamaCppClient::normalizeBaseUrl($base);
        }

        $endpoint = $base.'/chat/completions';

        $payload = [
            'model' => (string) $provider->model,
            'messages' => $messages,
            'temperature' => $params['temperature'],
            'max_tokens' => $params['max_tokens'],
        ];

        if ($params['top_p'] !== null) {
            $payload['top_p'] = $params['top_p'];
        }

        if ($wantJson && $params['supports_response_format']) {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        try {
            $response = Http::timeout($params['timeout_seconds'])
                ->when($provider->api_key !== null && $provider->api_key !== '', fn ($http) => $http->withToken($provider->api_key))
                ->post($endpoint, $payload);
        } catch (ConnectionException $e) {
            throw new LlmException('LLM connection failed: '.$e->getMessage(), ['provider' => $provider->name, 'endpoint' => $endpoint]);
        }

        if ($response->status() === 422 && $wantJson && $params['supports_response_format']) {
            // Some servers reject response_format: retry once without it.
            unset($payload['response_format']);

            try {
                $response = Http::timeout($params['timeout_seconds'])
                    ->when($provider->api_key !== null && $provider->api_key !== '', fn ($http) => $http->withToken($provider->api_key))
                    ->post($endpoint, $payload);
            } catch (ConnectionException $e) {
                throw new LlmException('LLM connection failed on retry: '.$e->getMessage(), ['provider' => $provider->name]);
            }
        }

        if ($response->status() >= 400) {
            throw new LlmException('LLM provider returned HTTP '.$response->status(), [
                'provider' => $provider->name,
                'endpoint' => $endpoint,
                'body' => mb_substr((string) $response->getBody(), 0, 300),
            ]);
        }

        $json = $response->json();

        $content = $json['choices'][0]['message']['content'] ?? null;

        if (! is_string($content) || trim($content) === '') {
            throw new LlmException('LLM response contained no completion content', ['provider' => $provider->name]);
        }

        return new LlmResponse($content, [
            'driver' => 'openai_compatible',
            'provider' => $provider->name,
            'model' => $provider->model,
            'http_status' => $response->status(),
            'usage' => $json['usage'] ?? null,
            'response_format_sent' => isset($payload['response_format']),
        ]);
    }
}
