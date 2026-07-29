<?php

declare(strict_types=1);

namespace PixBb\Service;

use PixBb\Config\AppConfig;
use PixBb\Exception\BankApiException;
use PixBb\Http\HttpClientInterface;

final class BbTokenProvider
{
    private string $cacheFile;

    public function __construct(private readonly AppConfig $config, private readonly HttpClientInterface $http)
    {
        $this->cacheFile = $config->root . '/storage/cache/bb-oauth-token-' . $config->bbEnvironment . '.json';
    }

    public function get(): string
    {
        if ($this->config->bbAccessToken !== '') {
            return preg_replace('/^Bearer\s+/i', '', trim($this->config->bbAccessToken)) ?? '';
        }

        $cached = $this->readCache();
        if ($cached !== null) {
            return $cached;
        }

        return $this->refresh();
    }

    public function invalidate(): void
    {
        if ($this->config->bbAccessToken === '' && is_file($this->cacheFile)) {
            @unlink($this->cacheFile);
        }
    }

    private function refresh(): string
    {
        $directory = dirname($this->cacheFile);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Nao foi possivel criar o cache OAuth.');
        }
        @chmod($directory, 0700);

        $lock = fopen($this->cacheFile . '.lock', 'c+');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Nao foi possivel bloquear o cache OAuth.');
        }

        try {
            $cached = $this->readCache();
            if ($cached !== null) {
                return $cached;
            }

            $authorization = $this->authorizationHeader();
            $form = ['grant_type' => 'client_credentials'];
            if ($this->config->bbOauthScope !== '') {
                $form['scope'] = $this->config->bbOauthScope;
            }

            $result = $this->http->request('POST', $this->config->bbOauthUrl, [
                'Authorization' => $authorization,
                'Content-Type' => 'application/x-www-form-urlencoded',
                'Accept' => 'application/json',
            ], http_build_query($form, '', '&', PHP_QUERY_RFC3986));

            $data = $result->json();
            if ($result->status < 200 || $result->status >= 300 || !is_string($data['access_token'] ?? null)) {
                throw new BankApiException('O BB recusou a autenticacao OAuth.', $result->status, self::safeError($data));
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

    private function authorizationHeader(): string
    {
        $basic = trim($this->config->bbBasicCredential);
        if ($basic !== '') {
            return str_starts_with(strtolower($basic), 'basic ') ? $basic : 'Basic ' . $basic;
        }
        return 'Basic ' . base64_encode($this->config->bbClientId . ':' . $this->config->bbClientSecret);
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
        return array_intersect_key($data, array_flip(['error', 'error_description', 'type', 'title', 'detail']));
    }
}
