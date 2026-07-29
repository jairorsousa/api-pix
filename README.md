# API Pix Banco do Brasil e C6 Bank em PHP puro

API sem banco de dados para:

- criar cobrança Pix imediata;
- consultar uma cobrança por `txid`;
- escolher explicitamente entre Banco do Brasil e C6 Bank;
- receber webhooks de pagamento e confirmar o evento consultando o banco correto;
- consultar o status manualmente quando necessário;
- manter uma trilha de auditoria em arquivos JSON Lines encadeados por HMAC.

## Requisitos

- PHP 8.2 ou superior com `curl`, `json` e `mbstring`;
- Composer;
- aplicação e credenciais da API Pix no Portal Developers BB;
- chave Pix ativa no Banco do Brasil.

Para habilitar o C6, também são necessários `ClientId`, `ClientSecret`, chave Pix
e o par de certificado/chave privada fornecido pelo banco.

## Configuração

O projeto já aponta para o arquivo local `credenciais-producao.txt`. Ele é ignorado pelo Git e não deve ser publicado. O leitor reconhece `appKey`, `clientID`, `clientSecret` e `basic`; `registrationAccessToken` não é usado como token de acesso à API Pix.

Edite `.env` e preencha pelo menos:

```dotenv
BB_PIX_KEY=sua-chave-pix-cadastrada-no-bb

# Mantenha false ate concluir a configuracao e homologacao.
C6_ENABLED=false
```

Em produção, altere `APP_API_KEY` e `AUDIT_HMAC_KEY`, defina `APP_ENV=production`, `BB_ENV=production` e use os URLs/credenciais de produção. Se o BB exigir mTLS para a aplicação, configure `BB_CERT_PATH`, `BB_CERT_KEY_PATH`, `BB_CERT_PASSWORD` e `BB_CERT_TYPE`.

Instalação e execução local:

```bash
composer dump-autoload --optimize
composer test
php -S 127.0.0.1:8080 router.php
```

## Endpoints

Todas as rotas, exceto `/health` e os callbacks `POST` dos webhooks, exigem
`X-API-Key` com o valor de `APP_API_KEY`.

O contrato completo para integracao por outros sistemas esta em [API-CONSUMO.md](API-CONSUMO.md).

### Criar cobrança imediata

`POST /api/v1/pix`

A rota acima e legado e continua criando no BB. As rotas explicitas usam o
mesmo JSON de entrada e o mesmo formato de resposta:

- `POST /api/v1/pix/bb`;
- `POST /api/v1/pix/c6`.

```json
{
  "valor": "10.50",
  "expiracao": 3600,
  "solicitacaoPagador": "Pedido 123",
  "devedor": {
    "cpf": "98765432100",
    "nome": "Cliente de Teste"
  }
}
```

`valor` deve ser uma string com duas casas decimais. `txid` e `chave` são
opcionais: a API gera o primeiro e usa `BB_PIX_KEY` ou `C6_PIX_KEY`, conforme a
rota. A resposta normalizada inclui `txid`, `status`, `location` e
`pixCopiaECola` quando o banco os fornecer.

```bash
curl -X POST http://127.0.0.1:8080/api/v1/pix \
  -H 'Content-Type: application/json' \
  -H 'X-API-Key: SUA_APP_API_KEY' \
  -d '{"valor":"10.50","solicitacaoPagador":"Pedido 123"}'
```

### Consultar status manualmente

As rotas legado `GET /api/v1/pix/{txid}` e
`GET /api/v1/pix/{txid}/status` continuam consultando o BB.

Para selecionar explicitamente o banco:

- `GET /api/v1/pix/bb/{txid}/status`;
- `GET /api/v1/pix/c6/{txid}/status`.

```bash
curl http://127.0.0.1:8080/api/v1/pix/SEU_TXID \
  -H 'X-API-Key: SUA_APP_API_KEY'
```

O campo normalizado `pago` é verdadeiro quando a cobrança está `CONCLUIDA` ou possui Pix liquidado na resposta do banco.

### Receber webhook

Rotas:

- BB: `POST /api/v1/webhooks/bb/pix`;
- C6: `POST /api/v1/webhooks/c6/pix`.

Cadastre no banco correspondente uma URL HTTPS publica. A API salva o payload
antes de processa-lo e consulta cada `txid` no mesmo banco antes de registrar
`pix.payment_confirmed`. Se a confirmacao falhar, responde `503` para permitir
a retentativa do webhook.

Se `BB_WEBHOOK_SECRET` estiver preenchido, cadastre a URL como:

```text
https://seu-dominio.com/api/v1/webhooks/bb/pix?token=SEU_SEGREDO
```

O segredo e uma protecao adicional; a verificacao definitiva continua sendo a
consulta ao banco correspondente.

O cadastro da URL no C6 tambem e feito por esta API. A operacao administrativa
abaixo exige `X-API-Key` e usa internamente o OAuth e o certificado mTLS do C6:

```bash
curl --fail-with-body -sS \
  -X PUT https://seu-dominio.com/api/v1/webhooks/c6/pix \
  -H 'Content-Type: application/json' \
  -H 'X-API-Key: SUA_APP_API_KEY' \
  -d '{"webhookUrl":"https://seu-dominio.com/api/v1/webhooks/c6/pix"}'
```

Quando `C6_WEBHOOK_SECRET` esta configurado, a API acrescenta o token
automaticamente a URL enviada ao banco; nao o informe no JSON.

### Consultar auditoria

`GET /api/v1/auditoria/pix/{txid}`

A rota legado considera o BB. Tambem existem:

- `GET /api/v1/auditoria/pix/bb/{txid}`;
- `GET /api/v1/auditoria/pix/c6/{txid}`.

A resposta inclui os eventos e `integridade: true` quando a cadeia HMAC de todos os arquivos está intacta. Os arquivos ficam em `storage/logs/pix-events-AAAA-MM.jsonl`, com bloqueio de escrita, rotação mensal e permissões `0600`. Tokens e credenciais são removidos; CPF/CNPJ e chave Pix são mascarados.

## Produção

O projeto inclui uma imagem PHP/Apache e um Compose com Cloudflare Tunnel. A API nao publica portas no host; `cloudflared` acessa o container pela rede interna e entrega o dominio `https://pix-bb.jrsystem.com.br`.

O procedimento completo de servidor, secrets, tunnel, webhook, atualizacao e backup esta em [DEPLOY.md](DEPLOY.md).

Sirva apenas a pasta `public/`, mantenha backup externo dos logs e use retencao
compativel com a politica da empresa. O endpoint `/health` nao testa os bancos e
pode ser usado pelo monitor de infraestrutura.

As URLs bancarias permanecem configuraveis. A especificacao funcional de
cobranca segue a API Pix do Banco Central, e ambos os provedores usam OAuth 2.0
Client Credentials com suas configuracoes e certificados isolados.
