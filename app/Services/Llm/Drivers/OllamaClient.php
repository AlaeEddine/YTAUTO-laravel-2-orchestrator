<?php

namespace App\Services\Llm\Drivers;

use App\Models\LlmProvider;
use App\Services\Llm\LlmException;
use App\Services\Llm\LlmResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Local Ollama driver: POST {base}/api/chat with native JSON output mode.
 */
class OllamaClient
{
    public function complete(LlmProvider $provider, array $messages, bool $wantJson): LlmResponse
    {
        $params = $provider->generationParams();
        $endpoint = rtrim((string) $provider->base_url, '/').'/api/chat';

        $payload = [
            'model' => (string) $provider->model,
            'messages' => $messages,
            'stream' => false,
            // Thinking-capable models (Qwen3.x) otherwise return an empty
            // "content" with the answer hidden in "thinking", burning tokens.
            'think' => (bool) ($provider->params['think'] ?? false),
            'options' => [
                'temperature' => $params['temperature'],
                'num_predict' => $params['max_tokens'],
                // Ollama defaults to a 4096-token window shared by prompt
                // and answer: a long Arabic prompt then truncates the JSON
                // mid-string. Give the small local model room to finish.
                'num_ctx' => (int) ($provider->params['num_ctx'] ?? 8192),
            ],
        ];

        if ($wantJson) {
            // Ollama enforces JSON output server-side with format: "json".
            $payload['format'] = 'json';
        }

        try {
            $response = Http::timeout($params['timeout_seconds'])->post($endpoint, $payload);
        } catch (ConnectionException $e) {
            throw new LlmException('Ollama connection failed: '.$e->getMessage(), ['endpoint' => $endpoint]);
        }

        if ($response->status() >= 400) {
            throw new LlmException('Ollama returned HTTP '.$response->status(), [
                'endpoint' => $endpoint,
                'body' => mb_substr((string) $response->getBody(), 0, 300),
            ]);
        }

        $json = $response->json();
        $content = $json['message']['content'] ?? null;

        if (! is_string($content) || trim($content) === '') {
            throw new LlmException('Ollama response contained no message content', ['endpoint' => $endpoint]);
        }

        return new LlmResponse($content, [
            'driver' => 'ollama',
            'provider' => $provider->name,
            'model' => $provider->model,
            'http_status' => $response->status(),
            'usage' => isset($json['prompt_eval_count'], $json['eval_count']) ? [
                'prompt_eval_count' => $json['prompt_eval_count'],
                'eval_count' => $json['eval_count'],
            ] : null,
        ]);
    }
}
