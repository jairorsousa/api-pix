<?php

declare(strict_types=1);

namespace PixBb\Service;

use PixBb\Exception\ProviderUnavailableException;

final class PixProviderRegistry
{
    /** @var array<string, PixProviderInterface> */
    private array $providers = [];

    public function __construct(PixProviderInterface ...$providers)
    {
        foreach ($providers as $provider) {
            $this->providers[strtolower($provider->name())] = $provider;
        }
    }

    public function get(string $name): PixProviderInterface
    {
        $normalized = strtolower(trim($name));
        if (!isset($this->providers[$normalized])) {
            throw new ProviderUnavailableException($normalized);
        }
        return $this->providers[$normalized];
    }
}
