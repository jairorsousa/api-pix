# Deploy Docker com Cloudflare Tunnel

Este deploy executa dois containers:

- `app`: API PHP/Apache, acessivel somente pela rede interna do Docker;
- `cloudflared`: conector de saida para o Cloudflare Tunnel.

Nenhuma porta da API e publicada no host. O acesso externo ocorre somente por `https://pix-bb.jrsystem.com.br`.

## 1. Requisitos do servidor

- Docker Engine e Docker Compose atualizados;
- acesso de saida do servidor para a internet;
- aplicacao Pix aprovada no ambiente de producao do BB;
- para habilitar o C6: credenciais de producao, chave Pix e certificado mTLS
  homologados no portal C6 Developers;
- dominio `jrsystem.com.br` administrado na Cloudflare;
- backup externo para `storage/logs`.

Clone o projeto e entre no diretorio:

```bash
git clone git@github.com:jairorsousa/api-pix.git
cd api-pix
cp .env.docker.example .env.docker
mkdir -p secrets/c6 storage/cache storage/logs
chmod 700 secrets secrets/c6 storage/cache storage/logs
```

Edite `.env.docker` e informe a chave Pix real. Os demais campos normalmente podem manter os valores sugeridos.

## 2. Preparar os secrets

Copie as credenciais e o PFX sem alterar seus conteudos:

```bash
install -m 600 /caminho/credenciais-producao.txt secrets/bb-credentials.txt
install -m 600 /caminho/certificado.pfx secrets/bb-certificate.pfx
```

Para habilitar o C6, instale os arquivos com estes nomes. O portal C6 fornece
normalmente certificado `.crt` e chave privada `.key`:

```bash
install -m 600 /caminho/c6-certificate.crt secrets/c6/c6-certificate.crt
install -m 600 /caminho/c6-certificate.key secrets/c6/c6-certificate.key
```

Grave `ClientId`, `ClientSecret` e chave Pix sem deixa-los no historico:

```bash
read -rsp "C6 ClientId: " C6_VALUE
printf '%s' "$C6_VALUE" > secrets/c6/c6-client-id.txt
unset C6_VALUE
read -rsp "C6 ClientSecret: " C6_VALUE
printf '%s' "$C6_VALUE" > secrets/c6/c6-client-secret.txt
unset C6_VALUE
read -rsp "C6 Pix key: " C6_VALUE
printf '%s' "$C6_VALUE" > secrets/c6/c6-pix-key.txt
unset C6_VALUE
chmod 600 secrets/c6/c6-*.txt secrets/c6/c6-certificate.crt secrets/c6/c6-certificate.key
```

Depois, defina `C6_ENABLED=true` em `.env.docker`. Enquanto estiver `false`, a
API continua atendendo o BB e as rotas C6 respondem `provider_unavailable`.

Gere chaves diferentes para autenticacao interna e auditoria:

```bash
openssl rand -hex 32 > secrets/app-api-key.txt
openssl rand -hex 32 > secrets/audit-hmac-key.txt
chmod 600 secrets/app-api-key.txt secrets/audit-hmac-key.txt
```

Grave a senha do PFX sem deixa-la no historico do terminal:

```bash
read -rsp "Senha do PFX: " BB_PFX_PASSWORD
printf '%s' "$BB_PFX_PASSWORD" > secrets/bb-certificate-password.txt
unset BB_PFX_PASSWORD
chmod 600 secrets/bb-certificate-password.txt
```

## 3. Criar o Cloudflare Tunnel

No painel Cloudflare Zero Trust:

1. Acesse `Networks` > `Tunnels` e crie um tunnel do tipo `cloudflared`.
2. Use um nome como `pix-bb-production`.
3. Selecione o conector Docker e copie somente o valor localizado depois de `--token`.
4. Cadastre um hostname publico com estes valores:

```text
Hostname: pix-bb.jrsystem.com.br
Type: HTTP
URL: http://app:80
```

Grave o token sem deixa-lo no historico:

```bash
read -rsp "Token do Cloudflare Tunnel: " CF_TUNNEL_TOKEN
printf '%s' "$CF_TUNNEL_TOKEN" > secrets/cloudflare-tunnel-token.txt
unset CF_TUNNEL_TOKEN
chmod 600 secrets/cloudflare-tunnel-token.txt
```

O container usa `--token-file`, portanto o token nao aparece no Compose, nas variaveis do container ou em `docker inspect`.

## 4. Subir os containers

Valide a configuracao antes do primeiro start:

```bash
docker compose --env-file .env.docker --profile tunnel config --quiet
docker compose --env-file .env.docker --profile tunnel build --pull
docker compose --env-file .env.docker --profile tunnel up -d
```

Confira o estado e os logs:

```bash
docker compose --env-file .env.docker --profile tunnel ps
docker compose --env-file .env.docker logs --tail=100 app
docker compose --env-file .env.docker --profile tunnel logs --tail=100 cloudflared
```

Teste primeiro pela rede interna e depois pelo dominio:

```bash
docker compose --env-file .env.docker exec app curl -fsS http://127.0.0.1/health
curl -fsS https://pix-bb.jrsystem.com.br/health
```

A resposta esperada e:

```json
{"status":"ok","environment":"production"}
```

## 5. Webhooks bancarios

Cadastre no BB:

```text
https://pix-bb.jrsystem.com.br/api/v1/webhooks/bb/pix
```

Se `BB_WEBHOOK_SECRET` estiver definido em `.env.docker`, inclua o mesmo segredo na URL cadastrada:

```text
https://pix-bb.jrsystem.com.br/api/v1/webhooks/bb/pix?token=SEU_SEGREDO
```

Na Cloudflare:

- nao proteja a rota do webhook com Cloudflare Access ou login interativo;
- nao aplique JavaScript Challenge, Managed Challenge ou bloqueio de bots nessa rota;
- crie uma regra de cache `Bypass` para todo o hostname da API;
- mantenha HTTPS obrigatorio;
- use regras de rate limit apenas nas rotas privadas, sem bloquear as retentativas do BB.

A aplicacao nao confia apenas no webhook: ela consulta a cobranca no BB antes de registrar o pagamento como confirmado.

Para cadastrar a URL no C6, chame a operacao administrativa da propria API.
Ela usa internamente `PUT /v2/pix/webhook/{chave}`, OAuth e mTLS:

```bash
curl --fail-with-body -sS \
  -X PUT https://pix-bb.jrsystem.com.br/api/v1/webhooks/c6/pix \
  -H 'Content-Type: application/json' \
  -H 'X-API-Key: SUA_APP_API_KEY' \
  -d '{"webhookUrl":"https://pix-bb.jrsystem.com.br/api/v1/webhooks/c6/pix"}'
```

Se `C6_WEBHOOK_SECRET` estiver definido, a API inclui o token automaticamente
na URL cadastrada; nao o informe no JSON. A resposta esperada possui
`registered: true`. A API confirma cada pagamento consultando o C6 antes de
registrar o evento.

## 6. Atualizar a aplicacao

```bash
git pull --ff-only
docker compose --env-file .env.docker --profile tunnel build --pull
docker compose --env-file .env.docker --profile tunnel up -d --remove-orphans
docker compose --env-file .env.docker --profile tunnel ps
```

Os secrets e logs ficam no host e nao sao substituidos durante o rebuild.

## 7. Operacao e backup

- copie `storage/logs` regularmente para outro servidor ou armazenamento imutavel;
- monitore a validade do PFX e renove-o antes do vencimento;
- monitore tambem a validade do certificado C6;
- rotacione o token do tunnel se houver suspeita de exposicao;
- nao use `docker compose down -v` em procedimentos de rotina;
- mantenha `.env.docker` e `secrets/` com permissoes restritas;
- consulte os eventos com `GET /api/v1/auditoria/pix/{txid}`.

Para parar sem apagar dados:

```bash
docker compose --env-file .env.docker --profile tunnel stop
```
