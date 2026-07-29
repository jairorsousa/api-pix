<?php

declare(strict_types=1);

namespace PixBb\Exception;

final class ProviderUnavailableException extends \RuntimeException
{
    public function __construct(public readonly string $provider)
    {
        parent::__construct('O provedor Pix ' . strtoupper($provider) . ' nao esta habilitado.');
    }
}
