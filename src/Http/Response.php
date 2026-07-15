<?php

declare(strict_types=1);

namespace PixBb\Http;

final readonly class Response
{
    /** @param array<string, mixed>|null $body @param array<string, string> $headers */
    public function __construct(public int $status, public ?array $body = null, public array $headers = [])
    {
    }

    /** @param array<string, mixed> $body @param array<string, string> $headers */
    public static function json(array $body, int $status = 200, array $headers = []): self
    {
        return new self($status, $body, $headers);
    }

    public function send(): never
    {
        http_response_code($this->status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }

        if ($this->body !== null) {
            echo json_encode($this->body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        exit;
    }
}
