<?php

namespace App\Integration\Narration;

use App\Contracts\NarrationGateway;
use App\Enums\NarrationPhase;
use App\Integration\Exceptions\NarrationIntegrationException;
use App\Support\NarrationJobStatus;
use App\Support\NarrationResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Real HTTP adapter for the Livliv narration module.
 *
 * Implements the submit / status / result contract documented in
 * docs/INTEGRATION_CONTRACT.md. Endpoints, payload field names, the
 * external-id path and the status vocabulary are ALL configurable
 * (config/narration.php) because they are PROPOSED defaults, not
 * verified endpoints: align them with the actual module after running
 *
 *     php artisan pipeline:inspect-narration
 *
 * This adapter never fakes responses. Unconfigured = explicit failure.
 */
class HttpNarrationGateway implements NarrationGateway
{
    public function isConfigured(): bool
    {
        $baseUrl = trim((string) config('narration.base_url', ''));

        return $baseUrl !== '';
    }

    public function submit(
        string $script,
        string $language,
        ?string $voice,
        array $meta = [],
    ): string {
        $this->assertConfigured();

        $body = [];

        foreach ((array) config('narration.submit.body', []) as $field => $template) {
            if (! is_string($template)) {
                continue;
            }
            $body[$field] = $this->substitute($template, [
                'script' => $script,
                'language' => $language,
                'voice' => (string) $voice,
                'title' => (string) ($meta['title'] ?? ''),
                'source_ref' => (string) ($meta['source_ref'] ?? ''),
                'avatar' => (string) ($meta['avatar'] ?? config('narration.avatar', '')),
                'meta_json' => (string) json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'tts' => (string) ($meta['tts'] ?? config('narration.tts', '')),
                'engine' => (string) ($meta['video_engine'] ?? config('narration.video_engine', '')),
                'format' => (string) ($meta['format'] ?? config('narration.video_format', '')),
                'profile' => (string) ($meta['profile'] ?? config('narration.creative_profile', '')),
                'payload_version' => (string) config('narration.payload_version', '2'),
            ]);
        }

        try {
            $response = $this->client()
                ->{strtolower((string) config('narration.submit.method', 'POST'))}(
                    (string) config('narration.submit.path', 'jobs'),
                    $body
                );
        } catch (ConnectionException $e) {
            throw NarrationIntegrationException::callFailed('submit', $e->getMessage());
        }

        if ($response->status() >= 500) {
            throw NarrationIntegrationException::callFailed('submit', 'HTTP '.$response->status().' from narration module');
        }

        if ($response->status() >= 400) {
            throw NarrationIntegrationException::invalidResponse('submit returned HTTP '.$response->status(), ['body' => mb_substr((string) $response->getBody(), 0, 300)]);
        }

        $json = $this->jsonOf($response, 'submit');

        return $this->stringAt($json, (string) config('narration.submit.id_field', 'id'))
            ?? throw NarrationIntegrationException::invalidResponse('no narration job id at field "'.config('narration.submit.id_field').'"');
    }

    public function status(string $externalId): NarrationJobStatus
    {
        $this->assertConfigured();

        $path = $this->pathWithId((string) config('narration.status.path', 'jobs/{id}'), $externalId);

        try {
            $response = $this->client()->get($path);
        } catch (ConnectionException $e) {
            throw NarrationIntegrationException::callFailed('status', $e->getMessage());
        }

        if ($response->status() >= 400) {
            throw NarrationIntegrationException::invalidResponse('status returned HTTP '.$response->status(), ['id' => $externalId]);
        }

        $json = $this->jsonOf($response, 'status');
        $raw = trim((string) ($this->stringAt($json, (string) config('narration.status.status_field', 'status')) ?? ''));

        return new NarrationJobStatus(
            phase: $this->mapPhase($raw),
            rawStatus: $raw,
            error: $this->stringAt($json, 'error') ?? $this->stringAt($json, 'message'),
            payload: is_array($json) ? $json : [],
        );
    }

    public function fetch(string $externalId): NarrationResult
    {
        $this->assertConfigured();

        // 1) Narration metadata: dedicated endpoint when configured, else
        //    the status payload itself.
        $meta = [];

        $metaPath = trim((string) config('narration.result.metadata.path', ''));

        if ($metaPath !== '') {
            $json = $this->getJson($this->pathWithId($metaPath, $externalId), 'result.metadata');
            $meta = is_array($json) ? $json : [];
        } else {
            $meta = $this->status($externalId)->payload;
        }

        // 2) Audio: either a URL field inside the metadata, or the fixed
        //    binary route.
        $audioUrl = null;
        $urlField = trim((string) config('narration.result.audio.url_field', ''));

        if ($urlField !== '') {
            $audioUrl = $this->stringAt($meta, $urlField);
        }

        $audio = null;
        $mimeType = null;
        $audioPath = trim((string) config('narration.result.audio.path', ''));

        if ($audioPath !== '') {
            try {
                $response = $this->client()
                    ->get($this->pathWithId($audioPath, $externalId));
            } catch (ConnectionException $e) {
                throw NarrationIntegrationException::callFailed('fetch audio', $e->getMessage());
            }

            if ($response->status() >= 400) {
                throw NarrationIntegrationException::invalidResponse('audio download returned HTTP '.$response->status(), ['id' => $externalId]);
            }

            $audio = (string) $response->getBody();
            $mimeType = (string) ($response->header('Content-Type') ?: 'audio/mpeg');
        } elseif ($audioUrl !== null && $audioUrl !== '') {
            $audio = $this->downloadUrl($audioUrl, $externalId);
            $mimeType = 'audio/mpeg';
        }

        // 3) Optional video asset (best-effort: a 404/5xx never fails the
        //    narration, the audio remains the primary deliverable).
        $video = null;
        $videoMime = null;
        $videoPath = trim((string) config('narration.result.video.path', ''));

        if ($videoPath !== '' && in_array((string) ($meta['video_status'] ?? ''), ['completed', 'rendering', ''], true)) {
            try {
                $response = $this->client()
                    ->get($this->pathWithId($videoPath, $externalId));

                if ($response->successful()) {
                    $body = (string) $response->getBody();

                    if (strlen($body) > 10000) {
                        $video = $body;
                        $videoMime = (string) ($response->header('Content-Type') ?: 'video/mp4');
                    }
                }
            } catch (\Throwable $e) {
                $video = null;
            }
        }

        return new NarrationResult(
            audio: ($audio !== '' ? $audio : null),
            mimeType: $mimeType,
            audioUrl: $audioUrl,
            metadata: $meta,
            video: $video,
            videoMimeType: $videoMime,
        );
    }

    public function probe(): array
    {
        if (! $this->isConfigured()) {
            return ['configured' => false, 'reachable' => false, 'detail' => 'NARRATION_BASE_URL is empty'];
        }

        try {
            $response = $this->client()->get('');
        } catch (ConnectionException $e) {
            return ['configured' => true, 'reachable' => false, 'detail' => $e->getMessage()];
        }

        return [
            'configured' => true,
            'reachable' => true,
            'detail' => 'HTTP '.$response->status(),
        ];
    }

    /* HELPERS */

    private function assertConfigured(): void
    {
        if (! $this->isConfigured()) {
            throw NarrationIntegrationException::notConfigured('NARRATION_BASE_URL is empty');
        }
    }

    private function client(): \Illuminate\Http\Client\PendingRequest
    {
        $request = Http::timeout((int) config('narration.timeout', 60))
            ->baseUrl(rtrim((string) config('narration.base_url'), '/'));

        $auth = (array) config('narration.auth', []);
        $type = (string) ($auth['type'] ?? 'none');

        if ($type === 'bearer' && ! empty($auth['token'])) {
            $request = $request->withToken((string) $auth['token']);
        } elseif ($type === 'basic') {
            $request = $request->withBasicAuth((string) ($auth['username'] ?? ''), (string) ($auth['password'] ?? ''));
        } elseif ($type === 'header' && ! empty($auth['token'])) {
            $request = $request->withHeaders([(string) ($auth['header'] ?? 'X-Auth-Token') => (string) $auth['token']]);
        }

        foreach ((array) config('narration.submit.headers', []) as $name => $value) {
            $request = $request->withHeaders([$name => $value]);
        }

        return $request;
    }

    private function pathWithId(string $path, string $id): string
    {
        return str_replace('{id}', rawurlencode($id), $path);
    }

    private function substitute(string $template, array $values): string
    {
        $text = $template;

        foreach ($values as $key => $value) {
            $text = str_replace('{{'.$key.'}}', (string) $value, $text);
        }

        return $text;
    }

    private function getJson(string $path, string $what): mixed
    {
        try {
            $response = $this->client()->get($path);
        } catch (ConnectionException $e) {
            throw NarrationIntegrationException::callFailed($what, $e->getMessage());
        }

        if ($response->status() >= 400) {
            throw NarrationIntegrationException::invalidResponse($what.' returned HTTP '.$response->status());
        }

        return $this->jsonOf($response, $what);
    }

    private function jsonOf($response, string $what): mixed
    {
        $contentType = (string) $response->header('Content-Type');

        if ($contentType === '' || str_contains($contentType, 'json')) {
            $json = $response->json();

            if (is_array($json)) {
                return $json;
            }
        }

        $decoded = json_decode((string) $response->getBody(), true);

        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            return $decoded;
        }

        throw NarrationIntegrationException::invalidResponse($what.' did not return JSON');
    }

    /** Resolve a dot path (e.g. "data.job.id") to a string, or null. */
    private function stringAt(array $json, string $path): ?string
    {
        $node = $json;

        foreach (explode('.', $path) as $segment) {
            if (! is_array($node) || ! array_key_exists($segment, $node)) {
                return null;
            }
            $node = $node[$segment];
        }

        return is_scalar($node) ? (string) $node : null;
    }

    private function mapPhase(string $raw): NarrationPhase
    {
        $value = mb_strtolower(trim($raw));

        if ($value === '') {
            return NarrationPhase::Unknown;
        }

        $completed = array_map('strtolower', (array) config('narration.status.completed_values', []));
        $failed = array_map('strtolower', (array) config('narration.status.failed_values', []));
        $generating = array_map('strtolower', (array) config('narration.status.generating_values', []));

        if (in_array($value, $completed, true)) {
            return NarrationPhase::Completed;
        }

        if (in_array($value, $failed, true)) {
            return NarrationPhase::Failed;
        }

        if (in_array($value, $generating, true)) {
            return NarrationPhase::Generating;
        }

        return NarrationPhase::Unknown;
    }

    private function downloadUrl(string $url, string $externalId): string
    {
        try {
            $response = Http::timeout((int) config('narration.timeout', 60))->get($url);
        } catch (ConnectionException $e) {
            throw NarrationIntegrationException::callFailed('audio url download', $e->getMessage());
        }

        if ($response->status() >= 400) {
            throw NarrationIntegrationException::invalidResponse('audio url download returned HTTP '.$response->status(), ['id' => $externalId]);
        }

        return (string) $response->getBody();
    }
}
