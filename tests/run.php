<?php

declare(strict_types=1);

$root = dirname(__DIR__);
putenv('APP_ENV=testing');
putenv('APP_API_KEY=' . str_repeat('a', 64));
putenv('AUDIT_HMAC_KEY=' . str_repeat('b', 64));
putenv('BB_ENV=homologation');
putenv('BB_CREDENTIALS_FILE=tests/fixtures/credentials.txt');
putenv('BB_PIX_KEY=pix@example.com');
putenv('BB_API_BASE_URL=https://api-pix.hm.bb.com.br/pix/v2');
putenv('BB_OAUTH_URL=https://oauth.hm.bb.com.br/oauth/token');
putenv('BB_CERT_PATH=');
putenv('BB_CERT_KEY_PATH=');
putenv('BB_CERT_PASSWORD=');
putenv('C6_ENABLED=false');
putenv('C6_ENV=sandbox');
putenv('C6_API_BASE_URL=https://baas-api-sandbox.c6bank.info/v2/pix');
putenv('C6_OAUTH_URL=https://baas-api-sandbox.c6bank.info/v1/auth/');
putenv('C6_CLIENT_ID=test-c6-client-id');
putenv('C6_CLIENT_SECRET=test-c6-client-secret');
putenv('C6_ACCESS_TOKEN=test-c6-access-token');
putenv('C6_PIX_KEY=c6@example.com');
putenv('C6_WEBHOOK_SECRET=');
putenv('C6_CERT_PATH=');
putenv('C6_CERT_KEY_PATH=');
putenv('C6_CERT_PASSWORD=');

require dirname(__DIR__) . '/bootstrap.php';

use PixBb\Application;
use PixBb\Audit\AuditLogger;
use PixBb\Audit\AuditReader;
use PixBb\Audit\AuditSanitizer;
use PixBb\Config\AppConfig;
use PixBb\Config\CredentialFile;
use PixBb\Config\Environment;
use PixBb\Controller\AuditController;
use PixBb\Controller\PixController;
use PixBb\Controller\WebhookController;
use PixBb\Exception\BankApiException;
use PixBb\Exception\ValidationException;
use PixBb\Http\HttpClientInterface;
use PixBb\Http\HttpResult;
use PixBb\Http\Request;
use PixBb\Service\C6PixClient;
use PixBb\Service\C6TokenProvider;
use PixBb\Service\PixProviderInterface;
use PixBb\Service\PixProviderRegistry;
use PixBb\Service\PixPayloadFactory;
use PixBb\Service\TxidGenerator;
use PixBb\Service\WebhookRegistrationProviderInterface;

$tests = [];

$tests['gera txid valido'] = static function (): void {
    $txid = TxidGenerator::generate();
    assertTrue(strlen($txid) === 32);
    assertTrue(TxidGenerator::isValid($txid));
};

$tests['le os nomes das credenciais do BB'] = static function (): void {
    $root = dirname(__DIR__);
    $credentials = CredentialFile::read('tests/fixtures/credentials.txt', $root);
    foreach (['appkey', 'clientid', 'clientsecret'] as $key) {
        assertTrue(isset($credentials[$key]) && $credentials[$key] !== '', 'Credencial ausente: ' . $key);
    }
};

$tests['le segredo a partir de arquivo'] = static function (): void {
    $file = sys_get_temp_dir() . '/pix-bb-secret-' . bin2hex(random_bytes(6));
    file_put_contents($file, "secret-value\n");
    putenv('TEST_SECRET_FILE=' . $file);
    try {
        assertSame('secret-value', Environment::get('TEST_SECRET'));
    } finally {
        putenv('TEST_SECRET_FILE');
        @unlink($file);
    }
};

$tests['monta cobranca imediata'] = static function (): void {
    $config = AppConfig::fromEnvironment(dirname(__DIR__));
    $factory = new PixPayloadFactory($config);
    $result = $factory->make([
        'valor' => '10.50',
        'chave' => 'pix@example.com',
        'solicitacaoPagador' => 'Pedido 123',
    ]);
    assertTrue(TxidGenerator::isValid($result['txid']));
    assertSame('10.50', $result['payload']['valor']['original']);
};

$tests['recusa valor sem duas casas'] = static function (): void {
    $config = AppConfig::fromEnvironment(dirname(__DIR__));
    $factory = new PixPayloadFactory($config);
    try {
        $factory->make(['valor' => '10', 'chave' => 'pix@example.com']);
    } catch (ValidationException) {
        return;
    }
    throw new RuntimeException('Era esperada uma ValidationException.');
};

$tests['mascara segredos e documentos'] = static function (): void {
    $clean = AuditSanitizer::clean([
        'access_token' => 'secret',
        'cpf' => '98765432100',
        'chave' => 'pix@example.com',
        'webhookUrl' => 'https://pix.example.com/callback?token=webhook-secret',
    ]);
    assertSame('[REDACTED]', $clean['access_token']);
    assertSame('*******2100', $clean['cpf']);
    assertTrue(!str_contains($clean['chave'], 'pix@example.com'));
    assertSame('https://pix.example.com/callback?[REDACTED]', $clean['webhookUrl']);
    assertTrue(!str_contains($clean['webhookUrl'], 'webhook-secret'));
};

$tests['encadeia e verifica auditoria'] = static function (): void {
    $directory = sys_get_temp_dir() . '/pix-bb-audit-' . bin2hex(random_bytes(6));
    $logger = new AuditLogger($directory, str_repeat('k', 32));
    $txid = TxidGenerator::generate();
    $logger->record('pix.created', ['valor' => '1.00'], $txid, 'correlation-123');
    $logger->record('pix.status_consulted', ['status' => 'ATIVA'], $txid, 'correlation-124');
    $logger->record('pix.webhook_received', ['items' => array_fill(0, 30, str_repeat('x', 4000))], $txid, 'correlation-125');
    $result = (new AuditReader($directory, $logger))->byTxid($txid);
    assertTrue($result['integridade']);
    assertSame(3, $result['total']);
};

$tests['health responde sem chamar o BB'] = static function (): void {
    $app = Application::fromEnvironment(dirname(__DIR__));
    $response = $app->handle(new Request('GET', '/health', [], [], ''));
    assertSame(200, $response->status);
    assertSame('ok', $response->body['status']);
};

$tests['autenticacao interna permite validar uma cobranca'] = static function (): void {
    $root = dirname(__DIR__);
    $config = AppConfig::fromEnvironment($root);
    $app = Application::fromEnvironment($root);
    $response = $app->handle(new Request(
        'POST',
        '/api/v1/pix',
        ['x-api-key' => $config->apiKey],
        [],
        '{"valor":"invalido","chave":"pix@example.com"}',
    ));
    assertSame(422, $response->status);
    assertSame('validation_error', $response->body['error']['code']);
};

$tests['rotas explicitas selecionam BB e C6 sem alterar a rota legada'] = static function (): void {
    [$app, $bb, $c6, $config] = makeTestApplication();
    $headers = ['x-api-key' => $config->apiKey];
    $legacyTxid = 'LEGADO202607290000000000000001';
    $bbTxid = 'BANCOBB20260729000000000000001';
    $c6Txid = 'BANCOC620260729000000000000001';

    $legacy = $app->handle(new Request('POST', '/api/v1/pix', $headers, [], json_encode([
        'txid' => $legacyTxid,
        'valor' => '10.50',
    ], JSON_THROW_ON_ERROR)));
    $explicitBb = $app->handle(new Request('POST', '/api/v1/pix/bb', $headers, [], json_encode([
        'txid' => $bbTxid,
        'valor' => '20.50',
    ], JSON_THROW_ON_ERROR)));
    $explicitC6 = $app->handle(new Request('POST', '/api/v1/pix/c6', $headers, [], json_encode([
        'txid' => $c6Txid,
        'valor' => '30.50',
    ], JSON_THROW_ON_ERROR)));
    $getLegacy = $app->handle(new Request('GET', '/api/v1/pix/' . $legacyTxid, $headers, [], ''));
    $getBb = $app->handle(new Request('GET', '/api/v1/pix/bb/' . $bbTxid . '/status', $headers, [], ''));
    $getC6 = $app->handle(new Request('GET', '/api/v1/pix/c6/' . $c6Txid . '/status', $headers, [], ''));

    assertSame(201, $legacy->status);
    assertSame(201, $explicitBb->status);
    assertSame(201, $explicitC6->status);
    assertSame(200, $getLegacy->status);
    assertSame(200, $getBb->status);
    assertSame(200, $getC6->status);
    assertSame([$legacyTxid, $bbTxid], array_column($bb->created, 'txid'));
    assertSame([$c6Txid], array_column($c6->created, 'txid'));
    assertSame('pix@example.com', $bb->created[0]['payload']['chave']);
    assertSame('c6@example.com', $c6->created[0]['payload']['chave']);
    assertSame([$legacyTxid, $bbTxid], $bb->consulted);
    assertSame([$c6Txid], $c6->consulted);
    assertSame('000201-C6', $explicitC6->body['data']['pixCopiaECola']);
};

$tests['rota C6 desabilitada nao interfere no BB'] = static function (): void {
    $root = dirname(__DIR__);
    $config = AppConfig::fromEnvironment($root);
    $app = Application::fromEnvironment($root);
    $response = $app->handle(new Request(
        'POST',
        '/api/v1/pix/c6',
        ['x-api-key' => $config->apiKey],
        [],
        '{"valor":"10.50"}',
    ));

    assertSame(503, $response->status);
    assertSame('provider_unavailable', $response->body['error']['code']);
    assertSame('c6', $response->body['error']['provider']);

    $registration = $app->handle(new Request(
        'PUT',
        '/api/v1/webhooks/c6/pix',
        ['x-api-key' => $config->apiKey],
        [],
        '{"webhookUrl":"https://pix.example.com/c6"}',
    ));
    assertSame(503, $registration->status);
    assertSame('provider_unavailable', $registration->body['error']['code']);
};

$tests['cliente C6 usa endpoint oficial e bearer sem app key do BB'] = static function (): void {
    $config = AppConfig::fromEnvironment(dirname(__DIR__));
    $http = new FakeHttpClient([
        new HttpResult(201, json_encode([
            'txid' => 'BANCOC620260729000000000000001',
            'status' => 'ATIVA',
            'pixCopiaECola' => '000201-C6',
        ], JSON_THROW_ON_ERROR)),
    ]);
    $tokens = new C6TokenProvider($config, $http);
    $client = new C6PixClient($config, $http, $tokens);
    $payload = [
        'calendario' => ['expiracao' => 3600],
        'valor' => ['original' => '10.50'],
        'chave' => 'c6@example.com',
    ];

    $client->createImmediateCharge('BANCOC620260729000000000000001', $payload);
    $request = $http->requests[0];

    assertSame('PUT', $request['method']);
    assertSame(
        'https://baas-api-sandbox.c6bank.info/v2/pix/cob/BANCOC620260729000000000000001',
        $request['url'],
    );
    assertSame('Bearer test-c6-access-token', $request['headers']['Authorization']);
    assertTrue(!str_contains($request['url'], 'gw-dev-app-key'));
    assertSame($payload, json_decode((string) $request['body'], true, 32, JSON_THROW_ON_ERROR));
};

$tests['cliente C6 cadastra webhook pela API Pix oficial'] = static function (): void {
    $config = AppConfig::fromEnvironment(dirname(__DIR__));
    $http = new FakeHttpClient([new HttpResult(200, '')]);
    $tokens = new C6TokenProvider($config, $http);
    $client = new C6PixClient($config, $http, $tokens);
    $webhookUrl = 'https://pix-bb.jrsystem.com.br/api/v1/webhooks/c6/pix';

    $client->registerWebhook($webhookUrl);
    $request = $http->requests[0];

    assertSame('PUT', $request['method']);
    assertSame(
        'https://baas-api-sandbox.c6bank.info/v2/pix/webhook/c6%40example.com',
        $request['url'],
    );
    assertSame('Bearer test-c6-access-token', $request['headers']['Authorization']);
    assertSame('application/problem+json', $request['headers']['Accept']);
    assertSame(
        ['webhookUrl' => $webhookUrl],
        json_decode((string) $request['body'], true, 32, JSON_THROW_ON_ERROR),
    );
};

$tests['OAuth C6 envia client credentials no formulario'] = static function (): void {
    $cacheFile = sys_get_temp_dir() . '/pix-c6-oauth-' . bin2hex(random_bytes(6)) . '.json';
    putenv('C6_ACCESS_TOKEN=');
    try {
        $config = AppConfig::fromEnvironment(dirname(__DIR__));
        $http = new FakeHttpClient([
            new HttpResult(200, '{"access_token":"token-gerado","expires_in":300,"token_type":"Bearer"}'),
        ]);
        $provider = new C6TokenProvider($config, $http, $cacheFile);

        assertSame('token-gerado', $provider->get());
        $request = $http->requests[0];
        parse_str((string) $request['body'], $form);
        assertSame('POST', $request['method']);
        assertSame('https://baas-api-sandbox.c6bank.info/v1/auth/', $request['url']);
        assertSame('test-c6-client-id', $form['client_id']);
        assertSame('test-c6-client-secret', $form['client_secret']);
        assertSame('client_credentials', $form['grant_type']);
    } finally {
        putenv('C6_ACCESS_TOKEN=test-c6-access-token');
        @unlink($cacheFile);
        @unlink($cacheFile . '.lock');
    }
};

$tests['cliente C6 renova token uma vez apos acesso negado'] = static function (): void {
    $cacheFile = sys_get_temp_dir() . '/pix-c6-oauth-retry-' . bin2hex(random_bytes(6)) . '.json';
    putenv('C6_ACCESS_TOKEN=');
    try {
        $config = AppConfig::fromEnvironment(dirname(__DIR__));
        $http = new FakeHttpClient([
            new HttpResult(200, '{"access_token":"token-antigo","expires_in":300}'),
            new HttpResult(403, '{"title":"Forbidden","status":403}'),
            new HttpResult(200, '{"access_token":"token-novo","expires_in":300}'),
            new HttpResult(200, '{"txid":"RETRYC620260729000000000000001","status":"ATIVA"}'),
        ]);
        $tokens = new C6TokenProvider($config, $http, $cacheFile);
        $client = new C6PixClient($config, $http, $tokens);

        $charge = $client->getCharge('RETRYC620260729000000000000001');

        assertSame('ATIVA', $charge['status']);
        assertSame(4, count($http->requests));
        assertSame('Bearer token-antigo', $http->requests[1]['headers']['Authorization']);
        assertSame('Bearer token-novo', $http->requests[3]['headers']['Authorization']);
    } finally {
        putenv('C6_ACCESS_TOKEN=test-c6-access-token');
        @unlink($cacheFile);
        @unlink($cacheFile . '.lock');
    }
};

$tests['webhook C6 confirma pagamento consultando o C6'] = static function (): void {
    [$app, , $c6] = makeTestApplication();
    $txid = 'WEBHOOKC62026072900000000000001';
    $c6->charge = [
        'txid' => $txid,
        'status' => 'CONCLUIDA',
        'pix' => [[
            'endToEndId' => 'E3187249520260729000000000000000',
            'txid' => $txid,
            'valor' => '10.50',
            'horario' => '2026-07-29T12:00:00-03:00',
        ]],
    ];

    $response = $app->handle(new Request(
        'POST',
        '/api/v1/webhooks/c6/pix',
        [],
        [],
        json_encode(['pix' => [[
            'endToEndId' => 'E3187249520260729000000000000000',
            'txid' => $txid,
            'valor' => '10.50',
            'horario' => '2026-07-29T12:00:00-03:00',
        ]]], JSON_THROW_ON_ERROR),
    ));

    assertSame(200, $response->status);
    assertSame(1, $response->body['confirmed']);
    assertSame([$txid], $c6->consulted);
};

$tests['rota administrativa cadastra webhook C6 e exige HTTPS'] = static function (): void {
    putenv('C6_WEBHOOK_SECRET=test-webhook-secret');
    try {
        [$app, $bb, $c6, $config] = makeTestApplication();
        $headers = ['x-api-key' => $config->apiKey];
        $webhookUrl = 'https://pix-bb.jrsystem.com.br/api/v1/webhooks/c6/pix';

        $response = $app->handle(new Request(
            'PUT',
            '/api/v1/webhooks/c6/pix',
            $headers,
            [],
            json_encode(['webhookUrl' => $webhookUrl], JSON_THROW_ON_ERROR),
        ));
        $invalid = $app->handle(new Request(
            'PUT',
            '/api/v1/webhooks/c6/pix',
            $headers,
            [],
            '{"webhookUrl":"http://127.0.0.1/callback"}',
        ));
        $unauthorized = $app->handle(new Request(
            'PUT',
            '/api/v1/webhooks/c6/pix',
            [],
            [],
            json_encode(['webhookUrl' => $webhookUrl], JSON_THROW_ON_ERROR),
        ));

        assertSame(200, $response->status);
        assertSame(true, $response->body['data']['registered']);
        assertSame('https://pix-bb.jrsystem.com.br/api/v1/webhooks/c6/pix?[REDACTED]', $response->body['data']['webhookUrl']);
        assertSame([$webhookUrl . '?token=test-webhook-secret'], $c6->registeredWebhooks);
        assertSame([], $bb->registeredWebhooks);
        assertSame(422, $invalid->status);
        assertSame(401, $unauthorized->status);
    } finally {
        putenv('C6_WEBHOOK_SECRET=');
    }
};

$tests['webhook legado do BB continua consultando o BB'] = static function (): void {
    [$app, $bb, $c6] = makeTestApplication();
    $txid = 'WEBHOOKBB2026072900000000000001';
    $bb->charge = [
        'txid' => $txid,
        'status' => 'CONCLUIDA',
        'pix' => [[
            'endToEndId' => 'E0000000020260729000000000000000',
            'txid' => $txid,
            'valor' => '10.50',
            'horario' => '2026-07-29T12:00:00-03:00',
        ]],
    ];

    $response = $app->handle(new Request(
        'POST',
        '/api/v1/webhooks/bb/pix',
        [],
        [],
        json_encode(['pix' => [[
            'endToEndId' => 'E0000000020260729000000000000000',
            'txid' => $txid,
            'valor' => '10.50',
            'horario' => '2026-07-29T12:00:00-03:00',
        ]]], JSON_THROW_ON_ERROR),
    ));

    assertSame(200, $response->status);
    assertSame(1, $response->body['confirmed']);
    assertSame([$txid], $bb->consulted);
    assertSame([], $c6->consulted);
};

$tests['erros bancarios preservam codigo BB e identificam C6'] = static function (): void {
    [$app, $bb, $c6, $config] = makeTestApplication();
    $headers = ['x-api-key' => $config->apiKey];
    $bb->failure = new BankApiException('Falha BB', 503, ['detail' => 'bb'], 'bb');
    $c6->failure = new BankApiException('Falha C6', 503, ['detail' => 'c6'], 'c6');

    $bbResponse = $app->handle(new Request(
        'POST',
        '/api/v1/pix',
        $headers,
        [],
        '{"txid":"ERROBB202607290000000000000001","valor":"10.50"}',
    ));
    $c6Response = $app->handle(new Request(
        'POST',
        '/api/v1/pix/c6',
        $headers,
        [],
        '{"txid":"ERROC6202607290000000000000001","valor":"10.50"}',
    ));

    assertSame(502, $bbResponse->status);
    assertSame('bb_api_error', $bbResponse->body['error']['code']);
    assertSame(502, $c6Response->status);
    assertSame('c6_api_error', $c6Response->body['error']['code']);
};

$tests['auditoria separa bancos mesmo quando o txid coincide'] = static function (): void {
    $directory = sys_get_temp_dir() . '/pix-multibank-audit-' . bin2hex(random_bytes(6));
    $logger = new AuditLogger($directory, str_repeat('m', 32));
    $reader = new AuditReader($directory, $logger);
    $txid = 'MESMOTXID2026072900000000000001';
    $logger->record('pix.created', ['status' => 'ATIVA'], $txid, 'correlation-bb', 'bb');
    $logger->record('pix.created', ['status' => 'ATIVA'], $txid, 'correlation-c6', 'c6');

    $bb = $reader->byTxid($txid, 500, 'bb');
    $c6 = $reader->byTxid($txid, 500, 'c6');

    assertTrue($bb['integridade']);
    assertTrue($c6['integridade']);
    assertSame(1, $bb['total']);
    assertSame(1, $c6['total']);
    assertSame('bb', $bb['eventos'][0]['provider']);
    assertSame('c6', $c6['eventos'][0]['provider']);

    $legacyTxid = 'AUDITLEGACY202607290000000000001';
    $logger->record('pix.created', ['status' => 'ATIVA'], $legacyTxid, 'correlation-legacy');
    $legacy = $reader->byTxid($legacyTxid, 500, 'bb');
    assertSame(1, $legacy['total']);
};

final class FakeHttpClient implements HttpClientInterface
{
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: ?string}> */
    public array $requests = [];

    /** @param list<HttpResult> $responses */
    public function __construct(private array $responses)
    {
    }

    public function request(string $method, string $url, array $headers = [], ?string $body = null): HttpResult
    {
        $this->requests[] = compact('method', 'url', 'headers', 'body');
        $response = array_shift($this->responses);
        if (!$response instanceof HttpResult) {
            throw new RuntimeException('Resposta HTTP falsa nao configurada.');
        }
        return $response;
    }
}

final class FakePixProvider implements PixProviderInterface, WebhookRegistrationProviderInterface
{
    /** @var list<array{txid: string, payload: array<string, mixed>}> */
    public array $created = [];
    /** @var list<string> */
    public array $consulted = [];
    /** @var array<string, mixed> */
    public array $charge = [];
    /** @var list<string> */
    public array $registeredWebhooks = [];
    public ?Throwable $failure = null;

    public function __construct(
        private readonly string $providerName,
        private readonly string $pixKey,
        private readonly string $copyPaste,
    ) {
    }

    public function name(): string
    {
        return $this->providerName;
    }

    public function defaultPixKey(): string
    {
        return $this->pixKey;
    }

    public function createImmediateCharge(string $txid, array $payload): array
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        $this->created[] = ['txid' => $txid, 'payload' => $payload];
        return [
            'txid' => $txid,
            'status' => 'ATIVA',
            'valor' => $payload['valor'],
            'chave' => $payload['chave'],
            'pixCopiaECola' => $this->copyPaste,
        ];
    }

    public function getCharge(string $txid): array
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        $this->consulted[] = $txid;
        return $this->charge !== [] ? $this->charge : [
            'txid' => $txid,
            'status' => 'ATIVA',
            'valor' => ['original' => '10.50'],
            'chave' => $this->pixKey,
            'pixCopiaECola' => $this->copyPaste,
        ];
    }

    public function registerWebhook(string $webhookUrl): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        $this->registeredWebhooks[] = $webhookUrl;
    }
}

$failures = 0;
foreach ($tests as $name => $test) {
    try {
        $test();
        echo "[OK] {$name}" . PHP_EOL;
    } catch (Throwable $exception) {
        $failures++;
        echo "[FAIL] {$name}: {$exception->getMessage()}" . PHP_EOL;
    }
}

echo PHP_EOL . count($tests) . ' testes, ' . $failures . ' falhas.' . PHP_EOL;
exit($failures === 0 ? 0 : 1);

function assertTrue(bool $condition, string $message = 'Condicao falsa.'): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function assertSame(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Esperado ' . var_export($expected, true) . ', recebido ' . var_export($actual, true) . '.');
    }
}

/** @return array{Application, FakePixProvider, FakePixProvider, AppConfig} */
function makeTestApplication(): array
{
    $root = dirname(__DIR__);
    $config = AppConfig::fromEnvironment($root);
    $bb = new FakePixProvider('bb', 'pix@example.com', '000201-BB');
    $c6 = new FakePixProvider('c6', 'c6@example.com', '000201-C6');
    $providers = new PixProviderRegistry($bb, $c6);
    $directory = sys_get_temp_dir() . '/pix-routing-audit-' . bin2hex(random_bytes(6));
    $logger = new AuditLogger($directory, str_repeat('r', 32));

    $app = new Application(
        $config,
        new PixController($providers, new PixPayloadFactory($config), $logger),
        new WebhookController($config, $providers, $logger),
        new AuditController(new AuditReader($directory, $logger)),
        $logger,
    );

    return [$app, $bb, $c6, $config];
}
