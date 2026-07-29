<?php

declare(strict_types=1);

namespace PixBb\Service;

interface PixProviderInterface
{
    public function name(): string;

    public function defaultPixKey(): string;

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function createImmediateCharge(string $txid, array $payload): array;

    /** @return array<string, mixed> */
    public function getCharge(string $txid): array;
}
