# FreeScout Agent API

Módulo do [FreeScout](https://freescout.net) que expõe uma API REST autenticada para agentes de IA (Paperclip) operarem o help desk: ler conversas, responder clientes, criar tickets, notas internas, status/assignee e clientes.

O repositório inteiro **é** o módulo (`module.json` na raiz) — instala-se clonando/sincronizando para `Modules/AgentApi` do FreeScout. Escritas usam os helpers internos do core (`Thread::createExtended`, `Conversation::create`, `Customer::create`), então replies e criações disparam os mesmos eventos e e-mails da UI.

## Autenticação

Todas as rotas (exceto `/ping`) exigem o header `X-Agent-Api-Key`, comparado com a env `AGENT_API_KEY` via `hash_equals`. As escritas são atribuídas ao usuário FreeScout configurado em `AGENT_API_USER_ID`.

## Endpoints

Base: `/api/agent`

| Método | Rota | Descrição |
|---|---|---|
| GET | `/ping` | Health check (público) |
| GET | `/mailboxes` | Lista mailboxes |
| GET | `/conversations` | Filtros: `mailbox_id`, `status` (active\|pending\|closed\|spam), `assignee_id`, `customer_id`, `q`, `page`, `per_page` (máx 100) |
| GET | `/conversations/{id}` | Conversa completa com threads |
| POST | `/conversations` | `{mailbox_id, subject, body(HTML), customer_email, customer_name?, assignee_id?, status?}` — **envia e-mail** |
| POST | `/conversations/{id}/reply` | `{body(HTML), status?, cc?, bcc?}` — **envia e-mail**; sem `status`, o core marca `pending` |
| POST | `/conversations/{id}/note` | `{body}` — nota interna, sem e-mail |
| PATCH | `/conversations/{id}` | `{status?}` e/ou `{assignee_id?}` (`null` desatribui) |
| GET | `/customers` | `?q=` (nome/email/empresa, like) ou `?email=` (exato) |
| POST | `/customers` | `{email, first_name?, last_name?, company?}` — upsert por e-mail |
| PUT | `/customers/{id}` | `{first_name?, last_name?, company?}` |
| GET | `/customers/{id}/conversations` | Histórico do cliente |

Respostas: `{data: …}`; listas trazem `meta` (paginação). Erros: `401`, `404`, `422` (validação Laravel em `errors` ou `{error}`).

Exemplo:

```bash
curl -s -H "X-Agent-Api-Key: $AGENT_API_KEY" \
  'https://support.isotton.com.br/api/agent/conversations?status=active&mailbox_id=2'
```

## Desenvolvimento local

Requisitos: Docker. O compose sobe FreeScout (imagem `nfrastack/freescout`) + MariaDB com o repo montado como módulo:

```bash
cd dev && docker compose up -d && cd ..
# primeira vez: aguardar init (~60s), depois:
docker exec dev-freescout-1 sh -c "cd /www/html && touch storage/.installed && php artisan freescout:clear-cache && php artisan module:enable AgentApi && php artisan freescout:clear-cache"
# seed da mailbox de teste (uma vez):
echo '$mb = App\Mailbox::firstOrCreate(["email" => "suporte-dev@example.com"], ["name" => "Suporte Dev"]);' | docker exec -i dev-freescout-1 sh -c "cd /www/html && php artisan tinker"
tests/smoke.sh
```

UI dev: http://localhost:8035 (`dev@example.com` / `devpassword123`).

Após alterar código PHP: `docker exec dev-freescout-1 sh -c "cd /www/html && php artisan freescout:clear-cache"` e rodar `tests/smoke.sh`.

**Atenção:** o init do container faz `chown` no volume `/data`, incluindo o bind mount do repo. Se perder acesso local aos arquivos após subir o compose:

```bash
docker run --rm -v "$PWD:/fix" alpine chown -R 1000:1000 /fix
```

## Deploy (produção Isotton)

```bash
scripts/deploy.sh
```

O script sincroniza o módulo via rsync para o volume do container no servidor, ajusta permissões, ativa o módulo e limpa caches.

Configuração (feita uma vez):

- Envs `AGENT_API_KEY` e `AGENT_API_USER_ID` no serviço do Coolify (mapeadas no `environment:` do compose).
- **Importante:** o php-fpm da imagem não enxerga env vars do container; o init regenera o `.env` do app a cada boot. As envs precisam ser reinjetadas no `.env` do app (`/www/html/.env`) após cada recriação de container, seguido de `php artisan freescout:clear-cache` (que faz `config:cache` — o CLI enxerga as envs). Hook recomendado: script no volume persistido chamado via `CONTAINER_INIT_POST_COMMAND_FREESCOUT`.
- Usuário FreeScout dedicado ("Agente IA") com acesso às mailboxes, id configurado em `AGENT_API_USER_ID`.

## Troubleshooting

- **404 nas rotas:** módulo inativo ou cache velho — `php artisan module:list`, `php artisan module:enable AgentApi`, `php artisan freescout:clear-cache`.
- **401 com chave correta:** `config('agentapi.api_key')` vazio — as envs não chegaram ao PHP (ver nota de deploy acima).
- **500:** `tail storage/logs/laravel-*.log` no container.
