<?php

declare(strict_types=1);

namespace PixBb;

use PixBb\Audit\AuditLogger;
use PixBb\Audit\AuditReader;
use PixBb\Config\AppConfig;
use PixBb\Controller\AuditController;
use PixBb\Controller\PixController;
use PixBb\Controller\WebhookController;
use PixBb\Exception\BankApiException;
use PixBb\Exception\ProviderUnavailableException;
use PixBb\Exception\UnauthorizedException;
use PixBb\Exception\ValidationException;
use PixBb\Http\HttpClient;
use PixBb\Http\Request;
use PixBb\Http\Response;
use PixBb\Service\BbPixClient;
use PixBb\Service\BbTokenProvider;
use PixBb\Service\C6PixClient;
use PixBb\Service\C6TokenProvider;
use PixBb\Service\PixPayloadFactory;
use PixBb\Service\PixProviderInterface;
use PixBb\Service\PixProviderRegistry;
use PixBb\Service\TxidGenerator;

final class Application
{
    public function __construct(
        private readonly AppConfig $config,
        private readonly PixController $pix,
        private readonly WebhookController $webhook,
        private readonly AuditController $audit,
        private readonly AuditLogger $logger,
    ) {
    }

    public static function fromEnvironment(string $root): self
    {
        $config = AppConfig::fromEnvironment($root);
        $bbHttp = new HttpClient($config, 'bb');
        $tokens = new BbTokenProvider($config, $bbHttp);
        $bb = new BbPixClient($config, $bbHttp, $tokens);
        /** @var list<PixProviderInterface> $providers */
        $providers = [$bb];
        if ($config->c6Enabled) {
            $c6Http = new HttpClient($config, 'c6');
            $c6Tokens = new C6TokenProvider($config, $c6Http);
            $providers[] = new C6PixClient($config, $c6Http, $c6Tokens);
        }
        $providerRegistry = new PixProviderRegistry(...$providers);
        $logger = new AuditLogger($config->auditLogDir, $config->auditKey);

        return new self(
            $config,
            new PixController($providerRegistry, new PixPayloadFactory($config), $logger),
            new WebhookController($config, $providerRegistry, $logger),
            new AuditController(new AuditReader($config->auditLogDir, $logger)),
            $logger,
        );
    }

    public function handle(Request $request): Response
    {
        $correlationId = $this->correlationId($request);
        $headers = ['X-Correlation-ID' => $correlationId];

        try {
            if (strlen($request->rawBody) > 1048576) {
                return Response::json(['error' => ['code' => 'payload_too_large', 'message' => 'Corpo excede 1 MB.']], 413, $headers);
            }
            if ($request->method === 'OPTIONS') {
                return new Response(204, null, $headers);
            }
            if ($request->method === 'GET' && $request->path === '/health') {
                return Response::json(['status' => 'ok', 'environment' => $this->config->environment], 200, $headers);
            }
            if ($request->method === 'POST' && $request->path === '/api/v1/webhooks/bb/pix') {
                return $this->withHeaders($this->webhook->receive($request, $correlationId, 'bb'), $headers);
            }
            if ($request->method === 'POST' && $request->path === '/api/v1/webhooks/c6/pix') {
                return $this->withHeaders($this->webhook->receive($request, $correlationId, 'c6'), $headers);
            }

            $this->authorize($request);

            if ($request->method === 'POST' && $request->path === '/api/v1/pix') {
                return $this->withHeaders($this->pix->create($request, $correlationId, 'bb'), $headers);
            }
            if ($request->method === 'POST' && preg_match('#^/api/v1/pix/(bb|c6)$#', $request->path, $matches) === 1) {
                return $this->withHeaders($this->pix->create($request, $correlationId, $matches[1]), $headers);
            }
            if ($request->method === 'PUT' && $request->path === '/api/v1/webhooks/c6/pix') {
                return $this->withHeaders($this->webhook->register($request, $correlationId, 'c6'), $headers);
            }
            if ($request->method === 'GET' && preg_match('#^/api/v1/pix/(bb|c6)/([A-Za-z0-9]{26,35})/status$#', $request->path, $matches) === 1) {
                return $this->withHeaders($this->pix->get($matches[2], $correlationId, 'manual', $matches[1]), $headers);
            }
            if ($request->method === 'GET' && preg_match('#^/api/v1/pix/([A-Za-z0-9]{26,35})(?:/status)?$#', $request->path, $matches) === 1) {
                return $this->withHeaders($this->pix->get($matches[1], $correlationId, 'manual', 'bb'), $headers);
            }
            if ($request->method === 'GET' && preg_match('#^/api/v1/auditoria/pix/(bb|c6)/([A-Za-z0-9]{26,35})$#', $request->path, $matches) === 1) {
                return $this->withHeaders($this->audit->byTxid($matches[2], $matches[1]), $headers);
            }
            if ($request->method === 'GET' && preg_match('#^/api/v1/auditoria/pix/([A-Za-z0-9]{26,35})$#', $request->path, $matches) === 1) {
                return $this->withHeaders($this->audit->byTxid($matches[1], 'bb'), $headers);
            }

            return Response::json(['error' => ['code' => 'not_found', 'message' => 'Rota nao encontrada.']], 404, $headers);
        } catch (ValidationException $exception) {
            return Response::json(['error' => ['code' => 'validation_error', 'message' => $exception->getMessage()]], 422, $headers);
        } catch (UnauthorizedException $exception) {
            return Response::json(['error' => ['code' => 'unauthorized', 'message' => $exception->getMessage()]], 401, $headers);
        } catch (ProviderUnavailableException $exception) {
            return Response::json(['error' => [
                'code' => 'provider_unavailable',
                'message' => $exception->getMessage(),
                'provider' => $exception->provider,
            ]], 503, $headers);
        } catch (BankApiException $exception) {
            return Response::json(['error' => array_filter([
                'code' => $exception->provider === 'bb' ? 'bb_api_error' : 'c6_api_error',
                'message' => $exception->getMessage(),
                'bank_status' => $exception->bankStatus ?: null,
                'details' => $exception->details,
            ], static fn (mixed $value): bool => $value !== null)], 502, $headers);
        } catch (\Throwable $exception) {
            try {
                $this->logger->record('application.error', ['type' => $exception::class, 'error' => $exception->getMessage()], null, $correlationId);
            } catch (\Throwable) {
            }
            $message = $this->config->environment === 'development' ? $exception->getMessage() : 'Erro interno.';
            return Response::json(['error' => ['code' => 'internal_error', 'message' => $message]], 500, $headers);
        }
    }

    private function authorize(Request $request): void
    {
        if ($this->config->apiKey === '' && $this->config->environment !== 'production') {
            return;
        }
        $provided = $request->header('x-api-key') ?? '';
        if ($provided === '') {
            $authorization = $request->header('authorization') ?? '';
            $provided = preg_replace('/^Bearer\s+/i', '', $authorization) ?? '';
        }
        if ($this->config->apiKey === '' || !hash_equals($this->config->apiKey, $provided)) {
            throw new UnauthorizedException('Credencial da API invalida.');
        }
    }

    private function correlationId(Request $request): string
    {
        $provided = $request->header('x-correlation-id');
        if ($provided !== null && preg_match('/^[A-Za-z0-9._-]{8,80}$/', $provided) === 1) {
            return $provided;
        }
        return bin2hex(random_bytes(16));
    }

    /** @param array<string, string> $headers */
    private function withHeaders(Response $response, array $headers): Response
    {
        return new Response($response->status, $response->body, array_merge($response->headers, $headers));
    }
}
