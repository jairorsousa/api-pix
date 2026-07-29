<?php

declare(strict_types=1);

namespace PixBb\Service;

use PixBb\Config\AppConfig;
use PixBb\Exception\BankApiException;
use PixBb\Http\HttpClientInterface;

final class C6TokenProvider
{
    private string $cacheFile;

    public function __construct(
        private readonly AppConfig $config,
        private readonly HttpClientInterface $http,
        ?string $cacheFile = null,
    ) {
        $this->cacheFile = $cacheFile ?? $config->root . '/storage/cache/c6-oauth-token-' . $config->c6Environment . '.json';
    }

    public function get(): string
    {
        if ($this->config->c6AccessToken !== '') {
            return preg_replace('/^Bearer\s+/i', '', trim($this->config->c6AccessToken)) ?? '';
        }

        $cached = $this->readCache();
        if ($cached !== null) {
            return $cached;
        }

        return $this->refresh();
    }

    public function invalidate(): void
    {
        if ($this->config->c6AccessToken === '' && is_file($this->cacheFile)) {
            @unlink($this->cacheFile);
        }
    }

    private function refresh(): string
    {
        $directory = dirname($this->cacheFile);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Nao foi possivel criar o cache OAuth do C6.');
        }
        @chmod($directory, 0700);

        $lock = fopen($this->cacheFile . '.lock', 'c+');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Nao foi possivel bloquear o cache OAuth do C6.');
        }

        try {
            $cached = $this->readCache();
            if ($cached !== null) {
                return $cached;
            }

            try {
                $result = $this->http->request('POST', $this->config->c6OauthUrl, [
                    'Content-Type' => 'application/x-www-form-urlencoded',
                    'Accept' => 'application/json',
                ], http_build_query([
                    'client_id' => $this->config->c6ClientId,
                    'client_secret' => $this->config->c6ClientSecret,
                    'grant_type' => 'client_credentials',
                ], '', '&', PHP_QUERY_RFC3986));
            } catch (\RuntimeException $exception) {
                throw new BankApiException($exception->getMessage(), 0, null, 'c6');
            }

            try {
                $data = $result->json('C6');
            } catch (\RuntimeException $exception) {
                throw new BankApiException($exception->getMessage(), $result->status, null, 'c6');
            }
            if ($result->status < 200 || $result->status >= 300 || !is_string($data['access_token'] ?? null)) {
                throw new BankApiException('O C6 recusou a autenticacao OAuth.', $result->status, self::safeError($data), 'c6');
            }

            $expiresIn = max(60, (int) ($data['expires_in'] ?? 300));
            $cache = [
                'access_token' => $data['access_token'],
                'expires_at' => time() + $expiresIn - min(60, (int) floor($expiresIn / 5)),
            ];
            file_put_contents($this->cacheFile, json_encode($cache, JSON_THROW_ON_ERROR), LOCK_EX);
            @chmod($this->cacheFile, 0600);
            return $data['access_token'];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function readCache(): ?string
    {
        if (!is_file($this->cacheFile)) {
            return null;
        }
        $raw = file_get_contents($this->cacheFile);
        if ($raw === false) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !is_string($data['access_token'] ?? null) || (int) ($data['expires_at'] ?? 0) <= time()) {
            return null;
        }
        return $data['access_token'];
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private static function safeError(array $data): array
    {
        return array_intersect_key($data, array_flip([
            'error', 'error_description', 'type', 'title', 'status', 'detail', 'correlationId', 'violacoes',
        ]));
    }
}
