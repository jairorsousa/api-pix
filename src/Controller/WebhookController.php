<?php

declare(strict_types=1);

namespace PixBb\Controller;

use PixBb\Audit\AuditLogger;
use PixBb\Config\AppConfig;
use PixBb\Exception\UnauthorizedException;
use PixBb\Exception\ValidationException;
use PixBb\Http\Request;
use PixBb\Http\Response;
use PixBb\Service\ChargePresenter;
use PixBb\Service\PixProviderRegistry;
use PixBb\Service\TxidGenerator;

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
}
