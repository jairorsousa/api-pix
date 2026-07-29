<?php

declare(strict_types=1);

namespace PixBb\Controller;

use PixBb\Audit\AuditLogger;
use PixBb\Http\Request;
use PixBb\Http\Response;
use PixBb\Service\ChargePresenter;
use PixBb\Service\PixPayloadFactory;
use PixBb\Service\PixProviderRegistry;

final class PixController
{
    public function __construct(
        private readonly PixProviderRegistry $providers,
        private readonly PixPayloadFactory $payloads,
        private readonly AuditLogger $audit,
    ) {
    }

    public function create(Request $request, string $correlationId, string $providerName = 'bb'): Response
    {
        $provider = $this->providers->get($providerName);
        $configurationName = $provider->name() === 'c6' ? 'C6_PIX_KEY' : 'BB_PIX_KEY';
        $charge = $this->payloads->make($request->json(), $provider->defaultPixKey(), $configurationName);
        $txid = $charge['txid'];
        $this->audit->record('pix.creation_requested', ['payload' => $charge['payload']], $txid, $correlationId, $provider->name());

        try {
            $result = $provider->createImmediateCharge($txid, $charge['payload']);
            $presented = ChargePresenter::present($result);
            $this->audit->record('pix.created', ['charge' => $presented], $txid, $correlationId, $provider->name());
            return Response::json(['data' => $presented], 201);
        } catch (\Throwable $exception) {
            $this->audit->record('pix.creation_failed', ['error' => $exception->getMessage()], $txid, $correlationId, $provider->name());
            throw $exception;
        }
    }

    public function get(string $txid, string $correlationId, string $source = 'manual', string $providerName = 'bb'): Response
    {
        $provider = $this->providers->get($providerName);
        try {
            $presented = ChargePresenter::present($provider->getCharge($txid));
            $this->audit->record('pix.status_consulted', ['source' => $source, 'charge' => $presented], $txid, $correlationId, $provider->name());
            return Response::json(['data' => $presented]);
        } catch (\Throwable $exception) {
            $this->audit->record('pix.status_consultation_failed', ['source' => $source, 'error' => $exception->getMessage()], $txid, $correlationId, $provider->name());
            throw $exception;
        }
    }
}
