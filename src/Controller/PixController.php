<?php

declare(strict_types=1);

namespace PixBb\Controller;

use PixBb\Audit\AuditLogger;
use PixBb\Http\Request;
use PixBb\Http\Response;
use PixBb\Service\BbPixClient;
use PixBb\Service\ChargePresenter;
use PixBb\Service\PixPayloadFactory;

final class PixController
{
    public function __construct(
        private readonly BbPixClient $bb,
        private readonly PixPayloadFactory $payloads,
        private readonly AuditLogger $audit,
    ) {
    }

    public function create(Request $request, string $correlationId): Response
    {
        $charge = $this->payloads->make($request->json());
        $txid = $charge['txid'];
        $this->audit->record('pix.creation_requested', ['payload' => $charge['payload']], $txid, $correlationId);

        try {
            $result = $this->bb->createImmediateCharge($txid, $charge['payload']);
            $presented = ChargePresenter::present($result);
            $this->audit->record('pix.created', ['charge' => $presented], $txid, $correlationId);
            return Response::json(['data' => $presented], 201);
        } catch (\Throwable $exception) {
            $this->audit->record('pix.creation_failed', ['error' => $exception->getMessage()], $txid, $correlationId);
            throw $exception;
        }
    }

    public function get(string $txid, string $correlationId, string $source = 'manual'): Response
    {
        try {
            $presented = ChargePresenter::present($this->bb->getCharge($txid));
            $this->audit->record('pix.status_consulted', ['source' => $source, 'charge' => $presented], $txid, $correlationId);
            return Response::json(['data' => $presented]);
        } catch (\Throwable $exception) {
            $this->audit->record('pix.status_consultation_failed', ['source' => $source, 'error' => $exception->getMessage()], $txid, $correlationId);
            throw $exception;
        }
    }
}
