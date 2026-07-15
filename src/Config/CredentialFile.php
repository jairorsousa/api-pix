<?php

declare(strict_types=1);

namespace PixBb\Config;

final class CredentialFile
{
    /** @return array<string, string> */
    public static function read(?string $path, string $root): array
    {
        if ($path === null || trim($path) === '') {
            return [];
        }

        $resolved = self::isAbsolute($path) ? $path : $root . '/' . $path;
        if (!is_file($resolved) || !is_readable($resolved)) {
            throw new \RuntimeException('Arquivo de credenciais do BB nao encontrado ou sem permissao de leitura.');
        }

        $credentials = [];
        $lines = file($resolved, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            throw new \RuntimeException('Nao foi possivel ler o arquivo de credenciais do BB.');
        }

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (preg_match('/^([A-Za-z][A-Za-z0-9_-]*)\s*[:=]\s*(.+)$/', $line, $matches) !== 1) {
                continue;
            }

            $credentials[strtolower($matches[1])] = trim($matches[2], " \t\n\r\0\x0B\"'");
        }

        return $credentials;
    }

    private static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }
}
