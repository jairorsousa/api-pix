<?php

declare(strict_types=1);

namespace PixBb\Controller;

use PixBb\Audit\AuditReader;
use PixBb\Http\Response;

final class AuditController
{
    public function __construct(private readonly AuditReader $reader)
    {
    }

    public function byTxid(string $txid, string $provider = 'bb'): Response
    {
        return Response::json(['data' => $this->reader->byTxid($txid, 500, $provider)]);
    }
}
