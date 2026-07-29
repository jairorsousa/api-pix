<?php

declare(strict_types=1);

namespace PixBb\Service;

use PixBb\Config\AppConfig;
use PixBb\Exception\BankApiException;
use PixBb\Http\HttpClientInterface;
use PixBb\Http\HttpResult;

final class BbPixClient implements PixProviderInterface
{
    public function __construct(
        private readonly AppConfig $config,
        private readonly HttpClientInterface $http,
        private readonly BbTokenProvider $tokens,
    ) {
    }

    public function name(): string
    {
        return 'bb';
    }

    public function defaultPixKey(): string
    {
        return $this->config->bbPixKey;
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function createImmediateCharge(string $txid, array $payload): array
    {
        return $this->call('PUT', '/cob/' . rawurlencode($txid), $payload);
    }

    /** @return array<string, mixed> */
    public function getCharge(string $txid): array
    {
        return $this->call('GET', '/cob/' . rawurlencode($txid));
    }

    /** @param array<string, mixed>|null $payload @return array<string, mixed> */
    private function call(string $method, string $path, ?array $payload = null, bool $retried = false): array
    {
        $separator = str_contains($path, '?') ? '&' : '?';
        $url = $this->config->bbApiBaseUrl . $path . $separator . http_build_query([
            'gw-dev-app-key' => $this->config->bbAppKey,
        ], '', '&', PHP_QUERY_RFC3986);

        $headers = [
            'Authorization' => 'Bearer ' . $this->tokens->get(),
            'Accept' => 'application/json',
        ];
        $body = null;
        if ($payload !== null) {
            $headers['Content-Type'] = 'application/json';
            $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }

        try {
            $result = $this->http->request($method, $url, $headers, $body);
        } catch (\RuntimeException $exception) {
            throw new BankApiException($exception->getMessage(), 0);
        }

        if ($result->status === 401 && !$retried && $this->config->bbAccessToken === '') {
            $this->tokens->invalidate();
            return $this->call($method, $path, $payload, true);
        }
        return $this->decode($result);
    }

    /** @return array<string, mixed> */
    private function decode(HttpResult $result): array
    {
        try {
            $data = $result->json();
        } catch (\RuntimeException $exception) {
            throw new BankApiException($exception->getMessage(), $result->status);
        }

        if ($result->status < 200 || $result->status >= 300) {
            $message = is_string($data['detail'] ?? null) ? $data['detail'] : 'O BB recusou a operacao Pix.';
            throw new BankApiException($message, $result->status, $this->safeBankError($data));
        }
        return $data;
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function safeBankError(array $data): array
    {
        $allowed = ['type', 'title', 'status', 'detail', 'violacoes', 'errors', 'error', 'error_description'];
        return array_intersect_key($data, array_flip($allowed));
    }
}
