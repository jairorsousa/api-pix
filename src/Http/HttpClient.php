<?php

declare(strict_types=1);

namespace PixBb\Http;

use PixBb\Config\AppConfig;

final class HttpClient
{
    public function __construct(private readonly AppConfig $config)
    {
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
        if ($this->config->bbCertPath !== null) {
            $options[CURLOPT_SSLCERT] = $this->config->bbCertPath;
            $options[CURLOPT_SSLCERTTYPE] = $this->config->bbCertType;
        }
        if ($this->config->bbCertKeyPath !== null) {
            $options[CURLOPT_SSLKEY] = $this->config->bbCertKeyPath;
        }
        if ($this->config->bbCertPassword !== null) {
            $options[CURLOPT_KEYPASSWD] = $this->config->bbCertPassword;
        }

        curl_setopt_array($curl, $options);
        $responseBody = curl_exec($curl);
        if ($responseBody === false) {
            $message = curl_error($curl);
            throw new \RuntimeException('Falha de transporte ao acessar o BB: ' . $message);
        }

        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        return new HttpResult($status, (string) $responseBody, $responseHeaders);
    }
}
