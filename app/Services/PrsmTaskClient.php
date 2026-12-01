<?php

declare(strict_types=1);

namespace Catch\Services;

use Catch\Core\Config;
use RuntimeException;

final class PrsmTaskClient
{
    public function __construct(private readonly Config $config)
    {
    }

    public function createTask(array $target, array $capture): array
    {
        [$baseUrl, $token] = $this->prepare($target);
        [$status, $decoded] = $this->post($baseUrl, '/api/tasks', $token, self::taskPayload($capture), 20);
        if ($status !== 201) {
            $message = is_array($decoded) ? trim((string) ($decoded['error']['message'] ?? '')) : '';
            throw new RuntimeException($message ?: 'Prsm rejected the task (HTTP ' . $status . ').');
        }

        return is_array($decoded['task'] ?? null) ? $decoded['task'] : [];
    }

    public function publishInboxMetric(string $token, int $count, string $updatedAt): void
    {
        [$status, $decoded] = $this->post($this->baseUrl(), '/api/metrics', $token, [
            'source' => 'catch',
            'key' => 'open_captures',
            'label' => 'Offene Captures',
            'value' => $count,
            'updatedAt' => $updatedAt,
        ], 4);
        if ($status !== 200 || ($decoded['ok'] ?? null) !== true) {
            throw new RuntimeException('PRSM rejected the inbox metric (HTTP ' . $status . ').');
        }
    }

    private function post(string $baseUrl, string $path, string $token, array $payload, int $timeout): array
    {
        $curl = curl_init($baseUrl . $path);
        if ($curl === false) {
            throw new RuntimeException('The Prsm request could not be prepared.');
        }
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Authorization: Bearer ' . $token,
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS => json_encode(
                $payload,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            ),
            CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => $this->config->bool('prsm.tls_verify', true),
            CURLOPT_SSL_VERIFYHOST => $this->config->bool('prsm.tls_verify', true) ? 2 : 0,
        ]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($curl);
        if ($body === false) {
            throw new RuntimeException('Prsm could not be reached' . ($curlError ? ': ' . $curlError : '.'));
        }
        return [$status, json_decode($body, true)];
    }

    private function baseUrl(): string
    {
        $baseUrl = rtrim(trim((string) $this->config->get('prsm.base_url', '')), '/');
        if (!filter_var($baseUrl, FILTER_VALIDATE_URL) || !preg_match('~^https?://~i', $baseUrl)) {
            throw new RuntimeException('The Prsm base URL is not configured.');
        }
        return $baseUrl;
    }

    public function prepare(array $target): array
    {
        $baseUrl = $this->baseUrl();
        $token = trim((string) ($target['config']['token'] ?? ''));
        if ($token === '') {
            throw new RuntimeException('Set a PRSM API token in General settings or on this target.');
        }

        return [$baseUrl, $token];
    }

    public static function taskPayload(array $capture): array
    {
        $fallback = trim((string) ($capture['text'] ?? ''))
            ?: trim((string) ($capture['url'] ?? ''))
            ?: 'Attachment';
        $title = trim((string) ($capture['title'] ?? '')) ?: $fallback;
        $title = trim((string) preg_replace('/\s+/u', ' ', $title));
        $title = mb_strimwidth($title, 0, 240, '');
        if ($title === '') {
            $title = 'Catch capture';
        }

        $parts = [];
        foreach ([
            'Text' => $capture['text'] ?? null,
            'URL' => $capture['url'] ?? null,
            'Extracted text' => $capture['extracted_text'] ?? null,
        ] as $label => $value) {
            $value = trim((string) $value);
            if ($value !== '' && !in_array($value, $parts, true)) {
                $parts[] = $label . ":\n" . $value;
            }
        }

        $payload = ['title' => $title];
        $description = trim(implode("\n\n", $parts));
        if ($description !== '') {
            $payload['description'] = mb_strimwidth($description, 0, 10000, '');
        }

        return $payload;
    }
}
