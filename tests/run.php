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

require dirname(__DIR__) . '/bootstrap.php';

use PixBb\Application;
use PixBb\Audit\AuditLogger;
use PixBb\Audit\AuditReader;
use PixBb\Audit\AuditSanitizer;
use PixBb\Config\AppConfig;
use PixBb\Config\CredentialFile;
use PixBb\Config\Environment;
use PixBb\Exception\ValidationException;
use PixBb\Http\Request;
use PixBb\Service\PixPayloadFactory;
use PixBb\Service\TxidGenerator;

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
    $clean = AuditSanitizer::clean(['access_token' => 'secret', 'cpf' => '98765432100', 'chave' => 'pix@example.com']);
    assertSame('[REDACTED]', $clean['access_token']);
    assertSame('*******2100', $clean['cpf']);
    assertTrue(!str_contains($clean['chave'], 'pix@example.com'));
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
