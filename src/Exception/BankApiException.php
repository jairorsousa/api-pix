<?php

declare(strict_types=1);

namespace PixBb\Exception;

final class BankApiException extends \RuntimeException
{
    /** @param array<string, mixed>|null $details */
    public function __construct(string $message, public readonly int $bankStatus = 0, public readonly ?array $details = null)
    {
        parent::__construct($message);
    }
}
