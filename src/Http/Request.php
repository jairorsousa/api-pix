<?php

declare(strict_types=1);

namespace PixBb\Http;

use PixBb\Exception\ValidationException;

final readonly class Request
{
    /** @param array<string, string> $headers @param array<string, string> $query */
    public function __construct(
        public string $method,
        public string $path,
        public array $headers,
        public array $query,
        public string $rawBody,
    ) {
    }

    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = (string) $value;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
        }

        return new self(
            method: strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            path: rtrim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/') ?: '/',
            headers: $headers,
            query: array_map('strval', $_GET),
            rawBody: file_get_contents('php://input') ?: '',
        );
    }

    /** @return array<string, mixed> */
    public function json(): array
    {
        if ($this->rawBody === '') {
            throw new ValidationException('O corpo JSON e obrigatorio.');
        }

        try {
            $object = json_decode($this->rawBody, false, 32, JSON_THROW_ON_ERROR);
            $data = json_decode($this->rawBody, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ValidationException('JSON invalido.');
        }

        if (!is_object($object) || !is_array($data)) {
            throw new ValidationException('O corpo JSON deve ser um objeto.');
        }
        return $data;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
