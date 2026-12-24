<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

class EbookStorageClient
{
    public function isConfigured(): bool
    {
        return $this->baseUrl() !== '' && $this->apiKey() !== '';
    }

    public function upload(string $path, string $filename, string $mimeType, string $assetType): array
    {
        $endpoint = $assetType === 'cover'
            ? $this->baseUrl() . '/api/assets/upload'
            : $this->baseUrl() . '/api/files/upload';
        $fields = $assetType === 'cover'
            ? ['asset_type' => 'cover', 'file' => new \CURLFile($path, $mimeType, $filename)]
            : ['file' => new \CURLFile($path, $mimeType, $filename)];
        return $this->request('POST', $endpoint, $fields);
    }

    public function createDownloadLink(int $fileId): array
    {
        return $this->request(
            'POST',
            $this->baseUrl() . '/api/download-links',
            ['file_id' => $fileId, 'expires_in_hours' => max(1, (int) ($_ENV['EBOOK_DOWNLOAD_TTL_HOURS'] ?? 48)), 'max_downloads' => 10000],
            true
        );
    }

    public function createUploadGrant(): array
    {
        return $this->request(
            'POST',
            $this->baseUrl() . '/api/upload-tokens',
            [],
            true
        );
    }

    public function getFile(int $fileId): array
    {
        return $this->request('GET', $this->baseUrl() . '/api/files/' . $fileId, [], false);
    }

    private function request(string $method, string $url, array $fields, bool $json = false): array
    {
        if (!$this->isConfigured()) {
            throw new RuntimeException('EBOOK_STORAGE_API_URL and EBOOK_STORAGE_API_KEY must be configured.');
        }
        if (!function_exists('curl_init')) {
            throw new RuntimeException('PHP cURL is required for ebook storage API uploads.');
        }

        $headers = ['X-API-Key: ' . $this->apiKey()];
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        if ($json) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($fields, JSON_THROW_ON_ERROR));
        } elseif ($method !== 'GET') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $fields);
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_TIMEOUT, 120);

        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if (!is_string($body) || $error !== '') {
            throw new RuntimeException('Ebook storage API request failed: ' . ($error ?: 'no response'));
        }
        $decoded = json_decode($body, true);
        if ($status < 200 || $status >= 300) {
            $message = is_array($decoded) ? ($decoded['error']['message'] ?? $decoded['error'] ?? 'request failed') : 'request failed';
            throw new RuntimeException('Ebook storage API request failed (' . $status . '): ' . $message);
        }
        if (!is_array($decoded)) {
            throw new RuntimeException('Ebook storage API returned invalid JSON.');
        }
        return $decoded;
    }

    private function baseUrl(): string
    {
        return rtrim((string) ($_ENV['EBOOK_STORAGE_API_URL'] ?? ''), '/');
    }

    private function apiKey(): string
    {
        return (string) ($_ENV['EBOOK_STORAGE_API_KEY'] ?? '');
    }
}
