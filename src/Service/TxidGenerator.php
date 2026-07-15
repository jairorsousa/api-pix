<?php

declare(strict_types=1);

namespace PixBb\Service;

final class TxidGenerator
{
    public static function generate(): string
    {
        return strtoupper(bin2hex(random_bytes(16)));
    }

    public static function isValid(string $txid): bool
    {
        return preg_match('/^[A-Za-z0-9]{26,35}$/', $txid) === 1;
    }
}
