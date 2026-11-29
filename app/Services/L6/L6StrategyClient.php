<?php

namespace App\Services\L6;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Client HTTP unique vers L6. Aucune ecriture dans L6 sauf le endpoint de
 * retour additif explicite; aucun secret n'est journalise.
 */
class L6StrategyClient
{
    private const TIMESTAMP_HEADER = 'X-L6-Timestamp';
    private const SIGNATURE_HEADER = 'X-L6-Signature';

    public function isConfigured(): bool
    {
        return config('l6_integration.base_url') !== ''
            && (bool) config('l6_integration.enabled');
    }

    /** @return array{contract: string, generated_at: string, count: int, strategies: array<int, array>} */
    public function fetchStrategies(): array
    {
        $this->assertConfigured();

        try {
            $response = Http::timeout((int) config('l6_integration.timeout_seconds', 5))
                ->retry((int) config('l6_integration.retry', 1), 100)
                ->acceptJson()
                ->get($this->url((string) config('l6_integration.export_path')));
        } catch (ConnectionException $e) {
            throw new L6IntegrationException('L6 indisponible ou timeout : '.$e->getMessage(), 0, $e);
        }

        if (in_array($response->status(), [401, 403], true)) {
            throw new L6IntegrationException('Authentification L6 invalide (HTTP '.$response->status().').');
        }

        if (! $response->successful()) {
            throw new L6IntegrationException('Export L6 impossible (HTTP '.$response->status().').');
        }

        $body = $response->body();
        $maxBytes = (int) config('l6_integration.max_body_kb', 1024) * 1024;
        if (strlen($body) > $maxBytes) {
            throw new L6IntegrationException('Export L6 trop volumineux (corps > '.$maxBytes.' octets).');
        }
        $this->verifyExportSignature($response, $body);

        $data = json_decode($body, true);
        if (! is_array($data)
            || ! is_string($data['contract'] ?? null)
            || ! in_array($data['contract'], (array) config('l6_integration.allowed_contracts'), true)
            || ! isset($data['generated_at'])
            || ! is_array($data['strategies'] ?? null)
            || (int) ($data['count'] ?? -1) !== count($data['strategies'])) {
            throw new L6IntegrationException('Enveloppe L6 invalide ou contrat non reconnu.');
        }

        $max = (int) config('l6_integration.max_items', 200);
        if (count($data['strategies']) > $max) {
            throw new L6IntegrationException("Export L6 trop volumineux (>.{$max} elements).");
        }

        return $data;
    }

    /** @param array<string, mixed> $event */
    public function sendFeedback(array $event): array
    {
        $this->assertConfigured();

        $json = json_encode(
            $event,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
        );

        $headers = ['Accept' => 'application/json'];
        $secret = (string) config('l6_integration.feedback_secret', '');
        if ($secret !== '') {
            $timestamp = now()->toIso8601String();
            $headers[self::TIMESTAMP_HEADER] = $timestamp;
            $headers[self::SIGNATURE_HEADER] = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$json, $secret);
        }

        try {
            $response = Http::timeout((int) config('l6_integration.timeout_seconds', 5))
                ->retry((int) config('l6_integration.retry', 1), 100)
                ->withHeaders($headers)
                ->withBody($json, 'application/json')
                ->post($this->url((string) config('l6_integration.feedback_path')));
        } catch (ConnectionException $e) {
            throw new L6IntegrationException('Retour L6 indisponible ou timeout : '.$e->getMessage(), 0, $e);
        }

        if (! $response->successful()) {
            throw new L6IntegrationException('Refus du retour L6 (HTTP '.$response->status().').');
        }

        $decoded = json_decode($response->body(), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function verifyExportSignature(Response $response, string $body): void
    {
        $secret = (string) config('l6_integration.export_secret', '');
        if ($secret === '') {
            return; // contrat historique non signe : comportement inchange
        }

        $timestamp = trim((string) $response->header(self::TIMESTAMP_HEADER, ''));
        $signature = trim((string) $response->header(self::SIGNATURE_HEADER, ''));
        if ($timestamp === '' || $signature === '') {
            throw new L6IntegrationException('Signature L6 absente alors qu un secret est configure.');
        }

        $time = strtotime($timestamp);
        if ($time === false || abs(time() - $time) > (int) config('l6_integration.signature_ttl_seconds', 300)) {
            throw new L6IntegrationException('Horodatage L6 hors fenetre anti-rejeu.');
        }

        $expected = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
        if (! hash_equals($expected, $signature)) {
            throw new L6IntegrationException('Signature L6 invalide : reponse modifiee ou secret different.');
        }
    }

    private function assertConfigured(): void
    {
        if (! $this->isConfigured()) {
            throw new L6IntegrationException(
                'Consommateur L6 desactive ou URL absente (L2_L6_INTEGRATION_ENABLED / L6_BASE_URL).'
            );
        }
    }

    private function url(string $path): string
    {
        return (string) config('l6_integration.base_url').$path;
    }
}
