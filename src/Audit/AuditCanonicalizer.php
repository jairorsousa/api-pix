<?php

declare(strict_types=1);

namespace PixBb\Audit;

final class AuditCanonicalizer
{
    /** @param array<string, mixed> $event */
    public static function encode(array $event): string
    {
        return json_encode(self::sort($event), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private static function sort(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(self::sort(...), $value);
        }
        ksort($value, SORT_STRING);
        foreach ($value as $key => $item) {
            $value[$key] = self::sort($item);
        }
        return $value;
    }
}
