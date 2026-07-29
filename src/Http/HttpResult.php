<?php

declare(strict_types=1);

namespace PixBb\Http;

final readonly class HttpResult
{
    /** @param array<string, string> $headers */
    public function __construct(public int $status, public string $body, public array $headers = [])
    {
    }

    /** @return array<string, mixed> */
    public function json(string $source = 'BB'): array
    {
        if ($this->body === '') {
            return [];
        }

        try {
            $data = json_decode($this->body, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \RuntimeException('O ' . $source . ' retornou uma resposta que nao e JSON.');
        }

        return is_array($data) ? $data : [];
    }
}
