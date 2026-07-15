# Deploy Docker com Cloudflare Tunnel

Este deploy executa dois containers:

- `app`: API PHP/Apache, acessivel somente pela rede interna do Docker;
- `cloudflared`: conector de saida para o Cloudflare Tunnel.

Nenhuma porta da API e publicada no host. O acesso externo ocorre somente por `https://pix-bb.jrsystem.com.br`.

## 1. Requisitos do servidor

- Docker Engine e Docker Compose atualizados;
- acesso de saida do servidor para a internet;
- aplicacao Pix aprovada no ambiente de producao do BB;
- dominio `jrsystem.com.br` administrado na Cloudflare;
- backup externo para `storage/logs`.

Clone o projeto e entre no diretorio:

```bash
git clone git@github.com:jairorsousa/api-pix.git
cd api-pix
cp .env.docker.example .env.docker
mkdir -p secrets storage/cache storage/logs
chmod 700 secrets storage/cache storage/logs
```

Edite `.env.docker` e informe a chave Pix real. Os demais campos normalmente podem manter os valores sugeridos.

## 2. Preparar os secrets

Copie as credenciais e o PFX sem alterar seus conteudos:

```bash
install -m 600 /caminho/credenciais-producao.txt secrets/bb-credentials.txt
install -m 600 /caminho/certificado.pfx secrets/bb-certificate.pfx
```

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

## 5. Webhook do Banco do Brasil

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
- rotacione o token do tunnel se houver suspeita de exposicao;
- nao use `docker compose down -v` em procedimentos de rotina;
- mantenha `.env.docker` e `secrets/` com permissoes restritas;
- consulte os eventos com `GET /api/v1/auditoria/pix/{txid}`.

Para parar sem apagar dados:

```bash
docker compose --env-file .env.docker --profile tunnel stop
```
