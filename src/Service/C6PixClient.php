<?php

declare(strict_types=1);

namespace PixBb\Service;

use PixBb\Config\AppConfig;
use PixBb\Exception\BankApiException;
use PixBb\Http\HttpClientInterface;
use PixBb\Http\HttpResult;

final class C6PixClient implements PixProviderInterface, WebhookRegistrationProviderInterface
{
    public function __construct(
        private readonly AppConfig $config,
        private readonly HttpClientInterface $http,
        private readonly C6TokenProvider $tokens,
    ) {
    }

    public function name(): string
    {
        return 'c6';
    }

    public function defaultPixKey(): string
    {
        return $this->config->c6PixKey;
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

    public function registerWebhook(string $webhookUrl): void
    {
        $this->call('PUT', '/webhook/' . rawurlencode($this->config->c6PixKey), [
            'webhookUrl' => $webhookUrl,
        ], 'application/problem+json');
    }

    /** @param array<string, mixed>|null $payload @return array<string, mixed> */
    private function call(
        string $method,
        string $path,
        ?array $payload = null,
        string $accept = 'application/json',
        bool $retried = false,
    ): array
    {
        $headers = [
            'Authorization' => 'Bearer ' . $this->tokens->get(),
            'Accept' => $accept,
        ];
        $body = null;
        if ($payload !== null) {
            $headers['Content-Type'] = 'application/json';
            $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }

        try {
            $result = $this->http->request($method, $this->config->c6ApiBaseUrl . $path, $headers, $body);
        } catch (\RuntimeException $exception) {
            throw new BankApiException($exception->getMessage(), 0, null, 'c6');
        }

        if (in_array($result->status, [401, 403], true) && !$retried && $this->config->c6AccessToken === '') {
            $this->tokens->invalidate();
            return $this->call($method, $path, $payload, $accept, true);
        }
        return $this->decode($result);
    }

    /** @return array<string, mixed> */
    private function decode(HttpResult $result): array
    {
        try {
            $data = $result->json('C6');
        } catch (\RuntimeException $exception) {
            throw new BankApiException($exception->getMessage(), $result->status, null, 'c6');
        }

        if ($result->status < 200 || $result->status >= 300) {
            $message = is_string($data['detail'] ?? null)
                ? $data['detail']
                : (is_string($data['title'] ?? null) ? $data['title'] : 'O C6 recusou a operacao Pix.');
            throw new BankApiException($message, $result->status, $this->safeBankError($data), 'c6');
        }
        return $data;
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function safeBankError(array $data): array
    {
        $allowed = ['type', 'title', 'status', 'detail', 'correlationId', 'violacoes', 'errors', 'error', 'error_description'];
        return array_intersect_key($data, array_flip($allowed));
    }
}
