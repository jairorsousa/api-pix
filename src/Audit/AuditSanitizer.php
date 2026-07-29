<?php

declare(strict_types=1);

namespace PixBb\Audit;

final class AuditSanitizer
{
    private const SECRET_KEYS = [
        'authorization', 'access_token', 'refresh_token', 'clientsecret', 'client_secret',
        'appkey', 'app_key', 'gw_dev_app_key', 'registrationaccesstoken', 'password', 'basic',
    ];

    public static function clean(mixed $value, ?string $key = null): mixed
    {
        $normalizedKey = $key === null ? null : strtolower(str_replace(['-', '.'], '_', $key));
        if ($normalizedKey !== null && in_array($normalizedKey, self::SECRET_KEYS, true)) {
            return '[REDACTED]';
        }
        if ($normalizedKey !== null && in_array($normalizedKey, ['cpf', 'cnpj'], true)) {
            return self::maskDocument((string) $value);
        }
        if ($normalizedKey === 'chave') {
            return self::maskPixKey((string) $value);
        }
        if (in_array($normalizedKey, ['webhookurl', 'webhook_url'], true)) {
            return self::maskUrlQuery((string) $value);
        }
        if (!is_array($value)) {
            return is_string($value) && strlen($value) > 4000 ? substr($value, 0, 4000) . '[TRUNCATED]' : $value;
        }

        $clean = [];
        foreach ($value as $itemKey => $item) {
            $clean[$itemKey] = self::clean($item, is_string($itemKey) ? $itemKey : null);
        }
        return $clean;
    }

    private static function maskDocument(string $value): string
    {
        $digits = preg_replace('/\D/', '', $value) ?? '';
        return strlen($digits) <= 4 ? '***' : str_repeat('*', strlen($digits) - 4) . substr($digits, -4);
    }

    private static function maskPixKey(string $value): string
    {
        if ($value === '') {
            return '';
        }
        $type = str_contains($value, '@') ? 'email' : (preg_match('/^\+?\d+$/', $value) === 1 ? 'telefone-documento' : 'aleatoria');
        return $type . ':sha256:' . substr(hash('sha256', $value), 0, 16);
    }

    private static function maskUrlQuery(string $value): string
    {
        $safe = preg_split('/[?#]/', $value, 2)[0] ?? $value;
        return str_contains($value, '?') ? $safe . '?[REDACTED]' : $safe;
    }
}
