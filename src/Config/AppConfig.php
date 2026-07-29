<?php

declare(strict_types=1);

namespace PixBb\Config;

final readonly class AppConfig
{
    /** @param array<string, string> $credentials */
    private function __construct(
        public string $root,
        public string $environment,
        public string $timezone,
        public string $apiKey,
        public string $auditKey,
        public string $auditLogDir,
        public string $bbEnvironment,
        public string $bbApiBaseUrl,
        public string $bbOauthUrl,
        public string $bbOauthScope,
        public string $bbAppKey,
        public string $bbClientId,
        public string $bbClientSecret,
        public string $bbBasicCredential,
        public string $bbAccessToken,
        public string $bbPixKey,
        public string $bbWebhookSecret,
        public ?string $bbCertPath,
        public ?string $bbCertKeyPath,
        public ?string $bbCertPassword,
        public string $bbCertType,
        public bool $c6Enabled,
        public string $c6Environment,
        public string $c6ApiBaseUrl,
        public string $c6OauthUrl,
        public string $c6ClientId,
        public string $c6ClientSecret,
        public string $c6AccessToken,
        public string $c6PixKey,
        public string $c6WebhookSecret,
        public ?string $c6CertPath,
        public ?string $c6CertKeyPath,
        public ?string $c6CertPassword,
        public string $c6CertType,
        public int $connectTimeout,
        public int $timeout,
    ) {
    }

    public static function fromEnvironment(string $root): self
    {
        $bbEnvironment = strtolower(Environment::get('BB_ENV', 'homologation') ?? 'homologation');
        $production = $bbEnvironment === 'production';
        $credentials = CredentialFile::read(Environment::get('BB_CREDENTIALS_FILE'), $root);
        $c6Enabled = Environment::bool('C6_ENABLED', false);
        $c6Environment = strtolower(Environment::get('C6_ENV', 'sandbox') ?? 'sandbox');
        $c6Production = $c6Environment === 'production';

        $config = new self(
            root: $root,
            environment: Environment::get('APP_ENV', 'development') ?? 'development',
            timezone: Environment::get('APP_TIMEZONE', 'America/Sao_Paulo') ?? 'America/Sao_Paulo',
            apiKey: Environment::get('APP_API_KEY', '') ?? '',
            auditKey: Environment::get('AUDIT_HMAC_KEY', '') ?? '',
            auditLogDir: self::absolutePath(Environment::get('AUDIT_LOG_DIR', 'storage/logs') ?? 'storage/logs', $root),
            bbEnvironment: $bbEnvironment,
            bbApiBaseUrl: rtrim(Environment::get('BB_API_BASE_URL', $production ? 'https://api-pix.bb.com.br/pix/v2' : 'https://api-pix.hm.bb.com.br/pix/v2') ?? '', '/'),
            bbOauthUrl: Environment::get('BB_OAUTH_URL', $production ? 'https://oauth.bb.com.br/oauth/token' : 'https://oauth.hm.bb.com.br/oauth/token') ?? '',
            bbOauthScope: Environment::get('BB_OAUTH_SCOPE', 'cob.write cob.read pix.read') ?? '',
            bbAppKey: Environment::get('BB_APP_KEY', $credentials['appkey'] ?? '') ?? '',
            bbClientId: Environment::get('BB_CLIENT_ID', $credentials['clientid'] ?? '') ?? '',
            bbClientSecret: Environment::get('BB_CLIENT_SECRET', $credentials['clientsecret'] ?? '') ?? '',
            bbBasicCredential: Environment::get('BB_BASIC_CREDENTIAL', $credentials['basic'] ?? '') ?? '',
            bbAccessToken: Environment::get('BB_ACCESS_TOKEN', '') ?? '',
            bbPixKey: Environment::get('BB_PIX_KEY', '') ?? '',
            bbWebhookSecret: Environment::get('BB_WEBHOOK_SECRET', '') ?? '',
            bbCertPath: self::nullablePath(Environment::get('BB_CERT_PATH'), $root),
            bbCertKeyPath: self::nullablePath(Environment::get('BB_CERT_KEY_PATH'), $root),
            bbCertPassword: self::nullable(Environment::get('BB_CERT_PASSWORD')),
            bbCertType: strtoupper(Environment::get('BB_CERT_TYPE', 'PEM') ?? 'PEM'),
            c6Enabled: $c6Enabled,
            c6Environment: $c6Environment,
            c6ApiBaseUrl: rtrim(Environment::get('C6_API_BASE_URL', $c6Production ? 'https://baas-api.c6bank.info/v2/pix' : 'https://baas-api-sandbox.c6bank.info/v2/pix') ?? '', '/'),
            c6OauthUrl: rtrim(Environment::get('C6_OAUTH_URL', $c6Production ? 'https://baas-api.c6bank.info/v1/auth/' : 'https://baas-api-sandbox.c6bank.info/v1/auth/') ?? '', '/') . '/',
            c6ClientId: Environment::get('C6_CLIENT_ID', '') ?? '',
            c6ClientSecret: Environment::get('C6_CLIENT_SECRET', '') ?? '',
            c6AccessToken: Environment::get('C6_ACCESS_TOKEN', '') ?? '',
            c6PixKey: Environment::get('C6_PIX_KEY', '') ?? '',
            c6WebhookSecret: Environment::get('C6_WEBHOOK_SECRET', '') ?? '',
            c6CertPath: self::nullablePath(Environment::get('C6_CERT_PATH'), $root),
            c6CertKeyPath: self::nullablePath(Environment::get('C6_CERT_KEY_PATH'), $root),
            c6CertPassword: self::nullable(Environment::get('C6_CERT_PASSWORD')),
            c6CertType: strtoupper(Environment::get('C6_CERT_TYPE', 'PEM') ?? 'PEM'),
            connectTimeout: Environment::int('HTTP_CONNECT_TIMEOUT', 10),
            timeout: Environment::int('HTTP_TIMEOUT', 30),
        );

        $config->validate();
        date_default_timezone_set($config->timezone);
        return $config;
    }

    private function validate(): void
    {
        if (!in_array($this->bbEnvironment, ['homologation', 'production'], true)) {
            throw new \RuntimeException('BB_ENV deve ser homologation ou production.');
        }
        if ($this->bbAppKey === '') {
            throw new \RuntimeException('BB appKey nao configurada.');
        }
        if ($this->bbAccessToken === '' && $this->bbBasicCredential === '' && ($this->bbClientId === '' || $this->bbClientSecret === '')) {
            throw new \RuntimeException('Configure BB_ACCESS_TOKEN ou as credenciais OAuth do BB.');
        }
        if ($this->c6Enabled) {
            if (!in_array($this->c6Environment, ['sandbox', 'production'], true)) {
                throw new \RuntimeException('C6_ENV deve ser sandbox ou production.');
            }
            if ($this->c6AccessToken === '' && ($this->c6ClientId === '' || $this->c6ClientSecret === '')) {
                throw new \RuntimeException('Configure C6_ACCESS_TOKEN ou C6_CLIENT_ID e C6_CLIENT_SECRET.');
            }
            if ($this->c6PixKey === '') {
                throw new \RuntimeException('C6_PIX_KEY nao configurada.');
            }
            if ($this->c6CertPath === null) {
                throw new \RuntimeException('C6_CERT_PATH nao configurado para o mTLS.');
            }
        }
        if ($this->environment === 'production' && (strlen($this->apiKey) < 32 || strlen($this->auditKey) < 32)) {
            throw new \RuntimeException('Em producao, APP_API_KEY e AUDIT_HMAC_KEY precisam ter ao menos 32 caracteres.');
        }
        if ($this->connectTimeout < 1 || $this->timeout < $this->connectTimeout) {
            throw new \RuntimeException('Timeouts HTTP invalidos.');
        }
    }

    private static function nullable(?string $value): ?string
    {
        return $value === null || trim($value) === '' ? null : trim($value);
    }

    private static function nullablePath(?string $path, string $root): ?string
    {
        $path = self::nullable($path);
        return $path === null ? null : self::absolutePath($path, $root);
    }

    private static function absolutePath(string $path, string $root): string
    {
        return str_starts_with($path, '/') ? $path : $root . '/' . $path;
    }
}
