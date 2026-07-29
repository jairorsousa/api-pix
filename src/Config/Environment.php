<?php

declare(strict_types=1);

namespace PixBb\Config;

final class Environment
{
    public static function load(string $file): void
    {
        if (!is_file($file)) {
            return;
        }

        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            throw new \RuntimeException('Nao foi possivel ler o arquivo .env.');
        }

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            [$name, $value] = array_pad(explode('=', $line, 2), 2, '');
            $name = trim($name);
            if ($name === '' || getenv($name) !== false) {
                continue;
            }

            $value = trim($value);
            if (strlen($value) >= 2 && (($value[0] === '"' && $value[-1] === '"') || ($value[0] === "'" && $value[-1] === "'"))) {
                $value = substr($value, 1, -1);
            }

            putenv($name . '=' . $value);
            $_ENV[$name] = $value;
        }
    }

    public static function get(string $name, ?string $default = null): ?string
    {
        $value = getenv($name);
        if ($value !== false) {
            return $value;
        }

        $secretFile = getenv($name . '_FILE');
        if ($secretFile === false || trim($secretFile) === '') {
            return $default;
        }
        if (!is_file($secretFile) || !is_readable($secretFile)) {
            throw new \RuntimeException('Arquivo secreto de ' . $name . ' nao encontrado ou sem permissao de leitura.');
        }

        $secret = file_get_contents($secretFile);
        if ($secret === false) {
            throw new \RuntimeException('Nao foi possivel ler o arquivo secreto de ' . $name . '.');
        }
        return rtrim($secret, "\r\n");
    }

    public static function int(string $name, int $default): int
    {
        $value = self::get($name);
        return $value === null || $value === '' ? $default : (int) $value;
    }

    public static function bool(string $name, bool $default): bool
    {
        $value = self::get($name);
        if ($value === null || trim($value) === '') {
            return $default;
        }

        return match (strtolower(trim($value))) {
            '1', 'true', 'yes', 'on' => true,
            '0', 'false', 'no', 'off' => false,
            default => throw new \RuntimeException($name . ' deve ser true ou false.'),
        };
    }
}
