<?php

declare(strict_types=1);

namespace PixBb\Audit;

final class AuditReader
{
    public function __construct(private readonly string $directory, private readonly AuditLogger $logger)
    {
    }

    /** @return array{integridade: bool, eventos: list<array<string, mixed>>, total: int} */
    public function byTxid(string $txid, int $limit = 500, ?string $provider = null): array
    {
        $files = glob($this->directory . '/pix-events-*.jsonl') ?: [];
        sort($files, SORT_STRING);
        $events = [];
        $integrity = true;

        foreach ($files as $file) {
            $previousHash = null;
            $handle = fopen($file, 'rb');
            if ($handle === false) {
                $integrity = false;
                continue;
            }
            while (($line = fgets($handle)) !== false) {
                $event = json_decode(trim($line), true);
                if (!is_array($event)) {
                    $integrity = false;
                    continue;
                }
                $storedHash = $event['hash'] ?? null;
                if (!is_string($storedHash) || ($event['previous_hash'] ?? null) !== $previousHash || !hash_equals($storedHash, $this->logger->hash($event))) {
                    $integrity = false;
                }
                $previousHash = is_string($storedHash) ? $storedHash : $previousHash;

                $eventProvider = is_string($event['provider'] ?? null) ? strtolower($event['provider']) : 'bb';
                if (($event['txid'] ?? null) === $txid && ($provider === null || $eventProvider === strtolower($provider))) {
                    $events[] = $event;
                }
            }
            fclose($handle);
        }

        $total = count($events);
        if ($total > $limit) {
            $events = array_slice($events, -$limit);
        }
        return ['integridade' => $integrity, 'eventos' => $events, 'total' => $total];
    }
}
