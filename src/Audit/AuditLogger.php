<?php

declare(strict_types=1);

namespace PixBb\Audit;

final class AuditLogger
{
    public function __construct(private readonly string $directory, private readonly string $hmacKey)
    {
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function record(string $eventName, array $data, ?string $txid, string $correlationId, ?string $provider = null): array
    {
        $this->ensureDirectory();
        $path = $this->directory . '/pix-events-' . date('Y-m') . '.jsonl';
        $handle = fopen($path, 'c+');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new \RuntimeException('Nao foi possivel abrir o log de auditoria.');
        }

        try {
            $event = [
                'id' => bin2hex(random_bytes(16)),
                'occurred_at' => date(DATE_ATOM),
                'event' => $eventName,
                'correlation_id' => $correlationId,
                'txid' => $txid,
                'provider' => $provider,
                'data' => AuditSanitizer::clean($data),
                'previous_hash' => $this->lastHash($handle),
            ];
            $event['hash'] = $this->hash($event);

            fseek($handle, 0, SEEK_END);
            if (fwrite($handle, AuditCanonicalizer::encode($event) . PHP_EOL) === false) {
                throw new \RuntimeException('Nao foi possivel gravar o log de auditoria.');
            }
            fflush($handle);
            if (function_exists('fsync')) {
                fsync($handle);
            }
            @chmod($path, 0600);
            return $event;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @param array<string, mixed> $event */
    public function hash(array $event): string
    {
        unset($event['hash']);
        $encoded = AuditCanonicalizer::encode($event);
        return $this->hmacKey === '' ? hash('sha256', $encoded) : hash_hmac('sha256', $encoded, $this->hmacKey);
    }

    private function ensureDirectory(): void
    {
        if (!is_dir($this->directory) && !mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Nao foi possivel criar o diretorio de auditoria.');
        }
        @chmod($this->directory, 0700);
    }

    /** @param resource $handle */
    private function lastHash($handle): ?string
    {
        fseek($handle, 0, SEEK_END);
        $size = ftell($handle);
        if ($size === false || $size === 0) {
            return null;
        }

        $position = $size;
        $tail = '';
        do {
            $length = min(8192, $position);
            $position -= $length;
            fseek($handle, $position, SEEK_SET);
            $chunk = fread($handle, $length);
            if ($chunk === false) {
                return null;
            }
            $tail = $chunk . $tail;
            $trimmed = rtrim($tail, "\r\n");
            $lastBreak = strrpos($trimmed, "\n");
        } while ($lastBreak === false && $position > 0);

        $lastLine = $lastBreak === false ? $trimmed : substr($trimmed, $lastBreak + 1);
        $last = json_decode($lastLine, true);
        return is_array($last) && is_string($last['hash'] ?? null) ? $last['hash'] : null;
    }
}
