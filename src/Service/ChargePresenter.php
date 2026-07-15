<?php

declare(strict_types=1);

namespace PixBb\Service;

final class ChargePresenter
{
    /** @param array<string, mixed> $charge @return array<string, mixed> */
    public static function present(array $charge): array
    {
        $payments = [];
        foreach (($charge['pix'] ?? []) as $pix) {
            if (!is_array($pix)) {
                continue;
            }
            $payments[] = array_filter([
                'endToEndId' => $pix['endToEndId'] ?? null,
                'txid' => $pix['txid'] ?? null,
                'valor' => $pix['valor'] ?? null,
                'horario' => $pix['horario'] ?? null,
                'infoPagador' => $pix['infoPagador'] ?? null,
            ], static fn (mixed $value): bool => $value !== null);
        }

        return array_filter([
            'txid' => $charge['txid'] ?? null,
            'status' => $charge['status'] ?? null,
            'pago' => ($charge['status'] ?? null) === 'CONCLUIDA' || count($payments) > 0,
            'revisao' => $charge['revisao'] ?? null,
            'calendario' => $charge['calendario'] ?? null,
            'valor' => $charge['valor'] ?? null,
            'chave' => $charge['chave'] ?? null,
            'solicitacaoPagador' => $charge['solicitacaoPagador'] ?? null,
            'location' => $charge['location'] ?? null,
            'loc' => $charge['loc'] ?? null,
            'pixCopiaECola' => $charge['pixCopiaECola'] ?? null,
            'pagamentos' => $payments,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
