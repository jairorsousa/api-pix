<?php

declare(strict_types=1);

namespace PixBb\Controller;

use PixBb\Audit\AuditLogger;
use PixBb\Audit\AuditSanitizer;
use PixBb\Config\AppConfig;
use PixBb\Exception\UnauthorizedException;
use PixBb\Exception\ValidationException;
use PixBb\Http\Request;
use PixBb\Http\Response;
use PixBb\Service\ChargePresenter;
use PixBb\Service\PixProviderRegistry;
use PixBb\Service\TxidGenerator;
use PixBb\Service\WebhookRegistrationProviderInterface;

final class WebhookController
{
    public function __construct(
        private readonly AppConfig $config,
        private readonly PixProviderRegistry $providers,
        private readonly AuditLogger $audit,
    ) {
    }

    public function receive(Request $request, string $correlationId, string $providerName = 'bb'): Response
    {
        $provider = $this->providers->get($providerName);
        $this->authorize($request, $provider->name());
        $body = $request->json();
        $items = $body['pix'] ?? null;
        if (!is_array($items) || !array_is_list($items) || count($items) > 100) {
            throw new ValidationException('Webhook deve conter uma lista pix com no maximo 100 itens.');
        }

        $this->audit->record('pix.webhook_received', ['payload' => $body], null, $correlationId, $provider->name());
        $verified = 0;
        $pending = 0;
        $ignored = 0;
        $seen = [];

        foreach ($items as $item) {
            $txid = is_array($item) ? (string) ($item['txid'] ?? '') : '';
            if (!TxidGenerator::isValid($txid) || isset($seen[$txid])) {
                $ignored++;
                continue;
            }
            $seen[$txid] = true;

            try {
                $charge = ChargePresenter::present($provider->getCharge($txid));
                $event = ($charge['pago'] ?? false) ? 'pix.payment_confirmed' : 'pix.webhook_not_confirmed';
                $this->audit->record($event, ['source' => 'webhook', 'charge' => $charge], $txid, $correlationId, $provider->name());
                $verified += ($charge['pago'] ?? false) ? 1 : 0;
                $pending += ($charge['pago'] ?? false) ? 0 : 1;
            } catch (\Throwable $exception) {
                $pending++;
                $this->audit->record('pix.webhook_verification_failed', [
                    'source' => 'webhook',
                    'error' => $exception->getMessage(),
                ], $txid, $correlationId, $provider->name());
            }
        }

        $status = $pending > 0 ? 503 : 200;
        return Response::json([
            'received' => true,
            'confirmed' => $verified,
            'pending' => $pending,
            'ignored' => $ignored,
        ], $status);
    }

    public function register(Request $request, string $correlationId, string $providerName = 'c6'): Response
    {
        $provider = $this->providers->get($providerName);
        if (!$provider instanceof WebhookRegistrationProviderInterface) {
            throw new \LogicException('O provedor nao suporta cadastro de webhook.');
        }

        $body = $request->json();
        $webhookUrl = $this->validateWebhookUrl($body['webhookUrl'] ?? null);
        $webhookUrl = $this->withWebhookSecret($webhookUrl, $provider->name());
        $safeUrl = (string) AuditSanitizer::clean($webhookUrl, 'webhookUrl');
        $this->audit->record(
            'pix.webhook_registration_requested',
            ['webhookUrl' => $webhookUrl],
            null,
            $correlationId,
            $provider->name(),
        );

        try {
            $provider->registerWebhook($webhookUrl);
            $this->audit->record(
                'pix.webhook_registered',
                ['webhookUrl' => $webhookUrl],
                null,
                $correlationId,
                $provider->name(),
            );
        } catch (\Throwable $exception) {
            $this->audit->record(
                'pix.webhook_registration_failed',
                ['webhookUrl' => $webhookUrl, 'error' => $exception->getMessage()],
                null,
                $correlationId,
                $provider->name(),
            );
            throw $exception;
        }

        return Response::json(['data' => [
            'provider' => $provider->name(),
            'registered' => true,
            'webhookUrl' => $safeUrl,
        ]]);
    }

    private function authorize(Request $request, string $provider): void
    {
        $secret = $provider === 'c6' ? $this->config->c6WebhookSecret : $this->config->bbWebhookSecret;
        if ($secret === '') {
            return;
        }
        $provided = $request->header('x-webhook-token') ?? ($request->query['token'] ?? '');
        if (!hash_equals($secret, $provided)) {
            throw new UnauthorizedException('Webhook nao autorizado.');
        }
    }

    private function validateWebhookUrl(mixed $value): string
    {
        if (!is_string($value)) {
            throw new ValidationException('webhookUrl e obrigatoria.');
        }

        $url = trim($value);
        $parts = parse_url($url);
        if (
            $url === ''
            || strlen($url) > 2048
            || filter_var($url, FILTER_VALIDATE_URL) === false
            || !is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || !is_string($parts['host'] ?? null)
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['fragment'])
        ) {
            throw new ValidationException('webhookUrl deve ser uma URL HTTPS publica e valida.');
        }

        $host = strtolower($parts['host']);
        $normalizedHost = trim($host, '[]');
        if (
            $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || (
                filter_var($normalizedHost, FILTER_VALIDATE_IP) !== false
                && filter_var($normalizedHost, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
            )
        ) {
            throw new ValidationException('webhookUrl deve usar um host publico.');
        }

        return $url;
    }

    private function withWebhookSecret(string $webhookUrl, string $provider): string
    {
        $secret = $provider === 'c6' ? $this->config->c6WebhookSecret : $this->config->bbWebhookSecret;
        if ($secret === '') {
            return $webhookUrl;
        }

        $query = [];
        parse_str((string) (parse_url($webhookUrl, PHP_URL_QUERY) ?? ''), $query);
        if (array_key_exists('token', $query)) {
            throw new ValidationException('Nao informe token em webhookUrl; ele e adicionado pela configuracao da API.');
        }

        $separator = str_contains($webhookUrl, '?') ? '&' : '?';
        return $webhookUrl . $separator . http_build_query(
            ['token' => $secret],
            '',
            '&',
            PHP_QUERY_RFC3986,
        );
    }
}
