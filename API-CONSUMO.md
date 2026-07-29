# API Pix BB e C6 - Guia de integracao

- Versao do documento: 1.1
- Ambiente: Producao
- Base URL: `https://pix-bb.jrsystem.com.br`

Este documento descreve o contrato HTTP que outro sistema deve usar para criar
cobrancas Pix imediatas, consultar seu status e consultar a trilha de auditoria.

## 1. Visao geral

O fluxo recomendado e:

1. O sistema consumidor escolhe o banco (`bb` ou `c6`).
2. Gera um `txid` unico para a operacao.
3. Envia a requisicao para a rota explicita do banco.
4. Apresenta o campo `pixCopiaECola` ao pagador.
5. Consulta a rota de status do mesmo banco ate o pagamento ser confirmado ou a cobranca expirar.
6. Considera o pagamento confirmado somente quando `data.pago` for `true`.

O sistema consumidor nao acessa diretamente as APIs bancarias e nao precisa
conhecer as credenciais ou os certificados dos bancos.

## 2. Autenticacao

Todas as rotas, exceto `/health` e os callbacks `POST` dos webhooks bancarios,
exigem a chave da aplicacao no header `X-API-Key`:

```http
X-API-Key: CHAVE_FORNECIDA_PELO_RESPONSAVEL_DA_API
```

A chave deve ser entregue aos desenvolvedores por um canal seguro e armazenada
no gerenciador de secrets ou nas variaveis protegidas do sistema consumidor.

Regras de seguranca:

- nunca enviar a chave na URL ou no corpo JSON;
- nunca gravar a chave em logs;
- nunca colocar a chave em JavaScript executado no navegador;
- consumir a API somente pelo backend do outro sistema;
- usar exclusivamente HTTPS;
- mascarar a chave em telas administrativas e ferramentas de observabilidade.

## 3. Convencoes HTTP

- Formato de entrada e saida: JSON UTF-8.
- Header para requisicoes com corpo: `Content-Type: application/json`.
- Respostas nao devem ser armazenadas em cache.
- Tamanho maximo do corpo: 1 MB.
- Valores monetarios devem ser strings com duas casas decimais, como `"10.50"`.
- Datas e horarios retornados pelos bancos devem ser tratados como ISO 8601.
- Campos opcionais podem nao aparecer na resposta.

Toda resposta inclui `X-Correlation-ID`. O consumidor pode enviar seu proprio
identificador para rastreamento:

```http
X-Correlation-ID: pedido-84721-tentativa-1
```

O valor precisa ter de 8 a 80 caracteres e pode conter letras, numeros, ponto,
sublinhado e hifen.

## 4. Verificar disponibilidade

### `GET /health`

Nao exige autenticacao. Confirma que a aplicacao esta executando, mas nao testa
a conexao com os bancos.

```bash
curl --fail-with-body -sS \
  'https://pix-bb.jrsystem.com.br/health'
```

Resposta `200 OK`:

```json
{
  "status": "ok",
  "environment": "production"
}
```

## 5. Criar cobranca Pix imediata

### Rotas de criacao

- Legado BB: `POST /api/v1/pix`
- BB explicito: `POST /api/v1/pix/bb`
- C6 explicito: `POST /api/v1/pix/c6`

As tres rotas recebem exatamente o mesmo corpo e devolvem o mesmo contrato
normalizado. A rota legado permanece vinculada ao Banco do Brasil.

### Corpo minimo

```json
{
  "txid": "PEDIDO202607150000000000000001",
  "valor": "10.50"
}
```

### Corpo completo

```json
{
  "txid": "PEDIDO202607150000000000000001",
  "valor": "10.50",
  "expiracao": 3600,
  "solicitacaoPagador": "Pagamento do pedido 84721",
  "devedor": {
    "cpf": "11144477735",
    "nome": "Cliente de Exemplo"
  },
  "infoAdicionais": [
    {
      "nome": "Pedido",
      "valor": "84721"
    }
  ]
}
```

### Campos da requisicao

| Campo | Tipo | Obrigatorio | Regras |
| --- | --- | --- | --- |
| `txid` | string | Recomendado | De 26 a 35 caracteres alfanumericos. Deve ser unico por cobranca. |
| `valor` | string | Sim | Positivo, com ponto e exatamente duas casas decimais. |
| `expiracao` | integer | Nao | Segundos entre 60 e 2147483647. Padrao: 3600. |
| `chave` | string | Nao | Chave Pix, com no maximo 77 caracteres. Normalmente deve ser omitida para usar a chave configurada na API. |
| `solicitacaoPagador` | string | Nao | Entre 1 e 140 caracteres. |
| `devedor` | object | Nao | Quando informado, exige `nome` e exatamente um entre `cpf` ou `cnpj`. |
| `devedor.nome` | string | Condicional | Obrigatorio dentro de `devedor`, maximo de 200 caracteres. |
| `devedor.cpf` | string | Condicional | Exatamente 11 digitos, sem pontuacao. |
| `devedor.cnpj` | string | Condicional | Exatamente 14 digitos, sem pontuacao. |
| `infoAdicionais` | array | Nao | No maximo 50 itens. |
| `infoAdicionais[].nome` | string | Condicional | Entre 1 e 50 caracteres. |
| `infoAdicionais[].valor` | string | Condicional | Entre 1 e 200 caracteres. |

Se `txid` for omitido, a API gera um identificador. Para integracoes entre
sistemas, o consumidor deve enviar seu proprio `txid`, pois ele permite repetir
a mesma operacao com seguranca depois de um timeout.

### Exemplo cURL

```bash
curl --fail-with-body -sS \
  -X POST 'https://pix-bb.jrsystem.com.br/api/v1/pix' \
  -H 'Content-Type: application/json' \
  -H 'X-API-Key: SUA_API_KEY' \
  -H 'X-Correlation-ID: pedido-84721-tentativa-1' \
  -d '{
    "txid": "PEDIDO202607150000000000000001",
    "valor": "10.50",
    "expiracao": 3600,
    "solicitacaoPagador": "Pagamento do pedido 84721"
  }'
```

### Resposta de sucesso

Status: `201 Created`

```json
{
  "data": {
    "txid": "PEDIDO202607150000000000000001",
    "status": "ATIVA",
    "pago": false,
    "revisao": 0,
    "calendario": {
      "criacao": "2026-07-15T19:30:00-03:00",
      "expiracao": 3600
    },
    "valor": {
      "original": "10.50"
    },
    "chave": "chave-pix-mascarada-no-exemplo",
    "solicitacaoPagador": "Pagamento do pedido 84721",
    "location": "pix.example/qr/v2/loc/123",
    "pixCopiaECola": "000201..."
  }
}
```

Os campos sao normalizados a partir da resposta do banco e alguns podem ser
omitidos quando o banco nao os retornar. Para apresentar o pagamento, use
`data.pixCopiaECola`. Nao monte manualmente um payload Pix a partir de outros
campos.

## 6. Consultar cobranca e pagamento

### Rotas de consulta

- Legado BB: `GET /api/v1/pix/{txid}/status`
- Legado BB alternativo: `GET /api/v1/pix/{txid}`
- BB explicito: `GET /api/v1/pix/bb/{txid}/status`
- C6 explicito: `GET /api/v1/pix/c6/{txid}/status`

A criacao e todas as consultas posteriores devem usar o mesmo banco.

```bash
curl --fail-with-body -sS \
  'https://pix-bb.jrsystem.com.br/api/v1/pix/PEDIDO202607150000000000000001/status' \
  -H 'X-API-Key: SUA_API_KEY' \
  -H 'X-Correlation-ID: pedido-84721-consulta-1'
```

Resposta `200 OK` antes do pagamento:

```json
{
  "data": {
    "txid": "PEDIDO202607150000000000000001",
    "status": "ATIVA",
    "pago": false,
    "valor": {
      "original": "10.50"
    },
    "pixCopiaECola": "000201..."
  }
}
```

Resposta `200 OK` depois do pagamento:

```json
{
  "data": {
    "txid": "PEDIDO202607150000000000000001",
    "status": "CONCLUIDA",
    "pago": true,
    "valor": {
      "original": "10.50"
    },
    "pagamentos": [
      {
        "endToEndId": "E0000000020260715220000000000000",
        "txid": "PEDIDO202607150000000000000001",
        "valor": "10.50",
        "horario": "2026-07-15T19:32:10-03:00"
      }
    ]
  }
}
```

O consumidor deve confirmar o pagamento usando `data.pago === true`. O status
`CONCLUIDA` e a presenca de um pagamento Pix fazem a API retornar `pago: true`.

O endpoint consulta o banco selecionado a cada chamada. Use retentativas com espera progressiva
e interrompa as consultas quando ocorrer uma destas condicoes:

- `data.pago` for `true`;
- a cobranca deixar de estar `ATIVA`;
- o prazo definido por `expiracao` terminar;
- o pedido for cancelado no sistema consumidor.

## 7. Consultar auditoria

### `GET /api/v1/auditoria/pix/{txid}`

Retorna os eventos auditaveis relacionados ao `txid`, limitados aos 500 eventos
mais recentes.

A rota acima e legado e considera o BB. Para selecao explicita:

- `GET /api/v1/auditoria/pix/bb/{txid}`
- `GET /api/v1/auditoria/pix/c6/{txid}`

```bash
curl --fail-with-body -sS \
  'https://pix-bb.jrsystem.com.br/api/v1/auditoria/pix/PEDIDO202607150000000000000001' \
  -H 'X-API-Key: SUA_API_KEY'
```

Resposta `200 OK`:

```json
{
  "data": {
    "integridade": true,
    "eventos": [
      {
        "event": "pix.created",
        "txid": "PEDIDO202607150000000000000001"
      }
    ],
    "total": 1
  }
}
```

`integridade: true` informa que a cadeia HMAC dos arquivos de auditoria foi
validada. A estrutura interna dos itens de `eventos` pode receber novos campos;
o consumidor nao deve depender de campos alem de `event`, `txid` e dos campos
que ele efetivamente precisa exibir.

## 8. Webhooks bancarios

`POST /api/v1/webhooks/bb/pix` e uma rota interna usada pelo Banco do Brasil.
`POST /api/v1/webhooks/c6/pix` e a rota equivalente usada pelo C6 Bank.
O sistema consumidor nao deve chamar essas rotas.

O cadastro administrativo do callback no C6 e realizado por:

`PUT /api/v1/webhooks/c6/pix`

Essa operacao exige `X-API-Key` e recebe:

```json
{
  "webhookUrl": "https://pix-bb.jrsystem.com.br/api/v1/webhooks/c6/pix"
}
```

`webhookUrl` deve ser uma URL HTTPS publica. A API usa a chave Pix configurada
em `C6_PIX_KEY`, obtém o token OAuth e executa o cadastro com mTLS no C6. Quando
`C6_WEBHOOK_SECRET` esta configurado, o token e acrescentado automaticamente;
nao deve ser enviado no JSON.

Atualmente, a API nao envia um webhook proprio para o sistema consumidor. A
confirmacao deve ser obtida pelo endpoint de consulta de status. Os webhooks
bancarios atualizam a trilha de auditoria e a API sempre confirma a cobranca
consultando o mesmo banco que enviou a notificacao.

## 9. Erros

Erros da aplicacao seguem este formato:

```json
{
  "error": {
    "code": "validation_error",
    "message": "valor deve ser positivo e usar duas casas decimais, por exemplo 10.50."
  }
}
```

| HTTP | `error.code` | Significado | Acao recomendada |
| --- | --- | --- | --- |
| `401` | `unauthorized` | API key ausente ou invalida. | Corrigir a credencial; nao repetir em loop. |
| `404` | `not_found` | Rota inexistente ou `txid` fora do formato da rota. | Corrigir URL e identificador. |
| `413` | `payload_too_large` | Corpo maior que 1 MB. | Reduzir o corpo. |
| `422` | `validation_error` | JSON ou campo invalido. | Corrigir os dados; nao repetir sem alteracao. |
| `500` | `internal_error` | Falha interna da API. | Registrar `X-Correlation-ID` e repetir com espera. |
| `502` | `bb_api_error` | Erro de comunicacao ou rejeicao do BB. | Registrar resposta e correlation ID; repetir somente quando apropriado. |
| `502` | `c6_api_error` | Erro de comunicacao ou rejeicao do C6. | Registrar resposta e correlation ID; repetir somente quando apropriado. |
| `503` | `provider_unavailable` | Banco solicitado ainda nao esta habilitado. | Nao repetir ate a configuracao ser concluida. |

Respostas `502` podem incluir `error.bank_status` e `error.details` com dados
adicionais fornecidos pelo banco. Esses campos sao opcionais.

A Cloudflare ou a infraestrutura tambem podem responder com `429` ou codigos
`5xx`. O consumidor deve aceitar respostas nao JSON nesses casos.

## 10. Idempotencia e retentativas

O `txid` e a chave de idempotencia da cobranca. Para cada pedido ou tentativa de
pagamento que represente uma nova cobranca:

1. Gere um `txid` alfanumerico de 26 a 35 caracteres.
2. Salve-o no banco de dados do sistema consumidor antes de chamar a API.
3. Envie sempre o mesmo `txid` ao repetir uma criacao que sofreu timeout.
4. Nunca gere outro `txid` apenas porque a primeira resposta nao chegou.
5. Antes de criar novamente, consulte a rota de status do mesmo banco.

Se o consumidor omitir o `txid`, cada nova chamada podera criar uma cobranca com
outro identificador. Por isso, a omissao nao e recomendada em producao.

Retentativas recomendadas:

- `401`, `404`, `413` e `422`: nao repetir automaticamente;
- timeout, `429`, `500`, `502` e outros `5xx`: usar espera progressiva;
- preservar o mesmo `txid` e `X-Correlation-ID` base durante a recuperacao;
- definir timeout HTTP do consumidor acima de 40 segundos;
- registrar status HTTP, `error.code`, `txid` e `X-Correlation-ID`, sem registrar a API key.

## 11. Checklist do sistema consumidor

- API key armazenada apenas no backend e em secret manager.
- `txid` persistido antes da criacao da cobranca.
- Banco (`bb` ou `c6`) persistido junto ao `txid`.
- Valor enviado como string com duas casas decimais.
- Resposta `201` armazenada junto ao pedido.
- `pixCopiaECola` apresentado sem modificacao.
- Pagamento confirmado somente com `data.pago: true`.
- Consultas com espera progressiva, sem polling agressivo.
- Erros e `X-Correlation-ID` registrados para suporte.
- CPF, CNPJ e dados do pagador protegidos nos logs do consumidor.
- Nenhuma chamada feita diretamente pelo navegador.

## 12. Dados que o responsavel da API deve fornecer

Para iniciar a integracao, os desenvolvedores precisam receber separadamente:

```text
Base URL: https://pix-bb.jrsystem.com.br
API key: entregar por canal seguro, nunca dentro deste documento
Ambiente: production
Contato tecnico: definir responsavel
```
