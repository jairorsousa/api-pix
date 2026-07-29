<?php

declare(strict_types=1);

namespace PixBb\Http;

use PixBb\Config\AppConfig;

final class HttpClient implements HttpClientInterface
{
    private ?string $certPath;
    private ?string $certKeyPath;
    private ?string $certPassword;
    private string $certType;
    private string $bankLabel;

    public function __construct(private readonly AppConfig $config, string $provider = 'bb')
    {
        if ($provider === 'c6') {
            $this->certPath = $config->c6CertPath;
            $this->certKeyPath = $config->c6CertKeyPath;
            $this->certPassword = $config->c6CertPassword;
            $this->certType = $config->c6CertType;
            $this->bankLabel = 'C6';
            return;
        }
        if ($provider !== 'bb') {
            throw new \InvalidArgumentException('Provedor HTTP desconhecido.');
        }

        $this->certPath = $config->bbCertPath;
        $this->certKeyPath = $config->bbCertKeyPath;
        $this->certPassword = $config->bbCertPassword;
        $this->certType = $config->bbCertType;
        $this->bankLabel = 'BB';
    }

    /** @param array<string, string> $headers */
    public function request(string $method, string $url, array $headers = [], ?string $body = null): HttpResult
    {
        $curl = curl_init($url);
        if ($curl === false) {
            throw new \RuntimeException('Nao foi possivel iniciar o cliente HTTP.');
        }

        $responseHeaders = [];
        $formattedHeaders = [];
        foreach ($headers as $name => $value) {
            $formattedHeaders[] = $name . ': ' . $value;
        }

        $options = [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => $this->config->connectTimeout,
            CURLOPT_TIMEOUT => $this->config->timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => $formattedHeaders,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $length = strlen($line);
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return $length;
            },
        ];

        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        if ($this->certPath !== null) {
            $options[CURLOPT_SSLCERT] = $this->certPath;
            $options[CURLOPT_SSLCERTTYPE] = $this->certType;
        }
        if ($this->certKeyPath !== null) {
            $options[CURLOPT_SSLKEY] = $this->certKeyPath;
        }
        if ($this->certPassword !== null) {
            $options[CURLOPT_KEYPASSWD] = $this->certPassword;
        }

        curl_setopt_array($curl, $options);
        $responseBody = curl_exec($curl);
        if ($responseBody === false) {
            $message = curl_error($curl);
            throw new \RuntimeException('Falha de transporte ao acessar o ' . $this->bankLabel . ': ' . $message);
        }

        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        return new HttpResult($status, (string) $responseBody, $responseHeaders);
    }
}
