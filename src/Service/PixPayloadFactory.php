<?php

declare(strict_types=1);

namespace PixBb\Service;

use PixBb\Config\AppConfig;
use PixBb\Exception\ValidationException;

final class PixPayloadFactory
{
    public function __construct(private readonly AppConfig $config)
    {
    }

    /** @param array<string, mixed> $input @return array{txid: string, payload: array<string, mixed>} */
    public function make(array $input, ?string $defaultPixKey = null, string $configurationName = 'BB_PIX_KEY'): array
    {
        $txid = isset($input['txid']) ? trim((string) $input['txid']) : TxidGenerator::generate();
        if (!TxidGenerator::isValid($txid)) {
            throw new ValidationException('txid deve conter de 26 a 35 caracteres alfanumericos.');
        }

        $value = $this->money($input['valor'] ?? null);
        $expiration = filter_var($input['expiracao'] ?? 3600, FILTER_VALIDATE_INT);
        if ($expiration === false || $expiration < 60 || $expiration > 2147483647) {
            throw new ValidationException('expiracao deve ser um inteiro entre 60 e 2147483647 segundos.');
        }

        $key = trim((string) ($input['chave'] ?? ($defaultPixKey ?? $this->config->bbPixKey)));
        if ($key === '' || mb_strlen($key) > 77) {
            throw new ValidationException('Informe uma chave Pix valida em chave ou ' . $configurationName . '.');
        }

        $payload = [
            'calendario' => ['expiracao' => $expiration],
            'valor' => ['original' => $value],
            'chave' => $key,
        ];

        if (isset($input['solicitacaoPagador'])) {
            $description = trim((string) $input['solicitacaoPagador']);
            if ($description === '' || mb_strlen($description) > 140) {
                throw new ValidationException('solicitacaoPagador deve ter entre 1 e 140 caracteres.');
            }
            $payload['solicitacaoPagador'] = $description;
        }

        if (isset($input['devedor'])) {
            $payload['devedor'] = $this->debtor($input['devedor']);
        }

        if (isset($input['infoAdicionais'])) {
            $payload['infoAdicionais'] = $this->additionalInfo($input['infoAdicionais']);
        }

        return ['txid' => $txid, 'payload' => $payload];
    }

    private function money(mixed $value): string
    {
        if (is_int($value) || is_float($value)) {
            $value = number_format((float) $value, 2, '.', '');
        }
        if (!is_string($value) || preg_match('/^(?:0|[1-9]\d{0,9})\.\d{2}$/', $value) !== 1 || (float) $value <= 0) {
            throw new ValidationException('valor deve ser positivo e usar duas casas decimais, por exemplo 10.50.');
        }
        return $value;
    }

    /** @return array<string, string> */
    private function debtor(mixed $debtor): array
    {
        if (!is_array($debtor) || array_is_list($debtor)) {
            throw new ValidationException('devedor deve ser um objeto.');
        }
        $name = trim((string) ($debtor['nome'] ?? ''));
        if ($name === '' || mb_strlen($name) > 200) {
            throw new ValidationException('devedor.nome e obrigatorio e deve ter no maximo 200 caracteres.');
        }

        $cpf = preg_replace('/\D/', '', (string) ($debtor['cpf'] ?? '')) ?? '';
        $cnpj = preg_replace('/\D/', '', (string) ($debtor['cnpj'] ?? '')) ?? '';
        if (($cpf === '') === ($cnpj === '')) {
            throw new ValidationException('Informe exatamente um de devedor.cpf ou devedor.cnpj.');
        }
        if ($cpf !== '' && strlen($cpf) !== 11) {
            throw new ValidationException('devedor.cpf deve conter 11 digitos.');
        }
        if ($cnpj !== '' && strlen($cnpj) !== 14) {
            throw new ValidationException('devedor.cnpj deve conter 14 digitos.');
        }
        return $cpf !== '' ? ['cpf' => $cpf, 'nome' => $name] : ['cnpj' => $cnpj, 'nome' => $name];
    }

    /** @return list<array{nome: string, valor: string}> */
    private function additionalInfo(mixed $items): array
    {
        if (!is_array($items) || !array_is_list($items) || count($items) > 50) {
            throw new ValidationException('infoAdicionais deve ser uma lista com no maximo 50 itens.');
        }
        $result = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new ValidationException('Cada informacao adicional deve ser um objeto.');
            }
            $name = trim((string) ($item['nome'] ?? ''));
            $value = trim((string) ($item['valor'] ?? ''));
            if ($name === '' || mb_strlen($name) > 50 || $value === '' || mb_strlen($value) > 200) {
                throw new ValidationException('infoAdicionais possui nome ou valor invalido.');
            }
            $result[] = ['nome' => $name, 'valor' => $value];
        }
        return $result;
    }
}
