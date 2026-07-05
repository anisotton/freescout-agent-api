# FreeScout Agent API — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Módulo FreeScout `AgentApi` expondo API REST autenticada para agentes Paperclip (ler/criar/responder conversas, notas, status, clientes), deployado em produção + skill `freescout` instalada no Paperclip.

**Architecture:** O repositório inteiro É o módulo (module.json na raiz) — deploy = clonar/rsync para `/data/Modules/AgentApi` no volume do container (`/www/html/Modules` é symlink para `/data/Modules`, já verificado em produção). Rotas JSON sob `/api/agent/*` sem middleware `web` (sem sessão/CSRF), autenticadas por header `X-Agent-Api-Key`. Escritas usam helpers internos do core (`Thread::createExtended`, `Conversation::create`, `Customer::create`) para disparar os mesmos eventos/e-mails da UI.

**Tech Stack:** PHP (Laravel 5.5 / FreeScout ≥1.8), nwidart/laravel-modules 2.7, Docker (nfrastack/freescout + MariaDB) para dev local, bash+curl para smoke tests.

## Global Constraints

- Sintaxe PHP conservadora (compatível PHP 7.4+): sem enums, sem readonly, sem constructor promotion.
- **NUNCA** escrever nas tabelas do FreeScout via SQL direto — sempre models/helpers do core.
- Nomes exatos do core (verificados no fonte): `Thread::createExtended($data, $conversation, $customer, $update_conv)`, `Conversation::create($data, $threads, $customer)` (retorna `['conversation'=>…,'thread'=>…]` ou `false`), `Customer::create($email, $data)` (upsert por e-mail), `Customer::setData($data, $replace_data = true, $save = false)`, `$conversation->setStatus($status, $user)`, `$conversation->setUser($user_id)` (`-1` = desatribuir), `$thread->getToArray()`, `$thread->getCcArray()`, `$customer->getMainEmail()`.
- Constantes do core: `Conversation::TYPE_EMAIL=1`, `STATUS_ACTIVE=1|STATUS_PENDING=2|STATUS_CLOSED=3|STATUS_SPAM=4`, `SOURCE_TYPE_API=3`, `STATE_PUBLISHED=2`; `Thread::TYPE_CUSTOMER=1|TYPE_MESSAGE=2|TYPE_NOTE=3|TYPE_LINEITEM=4`, `Thread::STATE_PUBLISHED=2`.
- Produção: servidor `root@38.242.232.132`, container `freescout-v11sns1lgwqcmbsndstiutbc`, app em `/www/html`, módulos persistidos em `/data/Modules`. URL: `https://support.isotton.com.br`.
- Paperclip: API `https://dashboard.lyra` (aceitar cert self-signed com `-k`), company `c282c1b4-cc48-404d-a349-b89e776b79b8`, key `<PAPERCLIP_API_KEY — ver util/acessos.txt>`. Servidor Lyra: `ssh anisotton@dashboard.lyra`, skills em `/home/anisotton/.paperclip/instances/default/companies/c282c1b4-cc48-404d-a349-b89e776b79b8/codex-home/skills/`.
- Commits frequentes no repo `/home/anisotton/IsottonCorp/code/freescout-agent-api` com `Co-Authored-By: Claude Fable 5 <noreply@anthropic.com>`.
- Fonte do FreeScout para consulta: `/tmp/claude-1000/-home-anisotton-IsottonCorp-util-agents-paperclip/1a583c98-2131-45f5-b7d2-570c3003d2e4/scratchpad/freescout` (se ausente, `git clone --depth 1 https://github.com/freescout-help-desk/freescout.git`).

## File Structure (final)

```
freescout-agent-api/            ← raiz do repo = módulo AgentApi
├── module.json                 ← manifesto nwidart
├── start.php                   ← carrega Http/routes.php
├── Config/config.php           ← api_key, user_id (env)
├── Providers/AgentApiServiceProvider.php
├── Http/
│   ├── routes.php
│   ├── Format.php              ← serialização JSON compartilhada
│   ├── Middleware/AgentApiAuth.php
│   └── Controllers/
│       ├── PingController.php
│       ├── MailboxesController.php
│       ├── ConversationsController.php
│       └── CustomersController.php
├── dev/docker-compose.yml      ← FreeScout local para testes
├── tests/smoke.sh              ← testes curl (cresce a cada task)
├── scripts/deploy.sh           ← deploy produção
├── skill/SKILL.md              ← skill Paperclip
├── README.md
└── docs/superpowers/...        ← spec + este plano
```

---

### Task 1: Ambiente dev + esqueleto do módulo + ping

**Files:**
- Create: `module.json`, `start.php`, `Providers/AgentApiServiceProvider.php`, `Config/config.php`, `Http/routes.php`, `Http/Controllers/PingController.php`, `dev/docker-compose.yml`, `tests/smoke.sh`, `.gitignore`

**Interfaces:**
- Produces: FreeScout local em `http://localhost:8025` com o módulo ativo; `tests/smoke.sh` executável com helpers `req`/`check` usados por todas as tasks seguintes; rota pública `GET /api/agent/ping`.

- [ ] **Step 1: Escrever o smoke test (falhando)**

`tests/smoke.sh`:

```bash
#!/usr/bin/env bash
# Smoke tests da AgentApi. Uso: BASE_URL=http://localhost:8025 API_KEY=dev-key-123 tests/smoke.sh
set -uo pipefail

BASE_URL="${BASE_URL:-http://localhost:8025}"
API_KEY="${API_KEY:-dev-key-123}"
FAIL=0
BODY=""
STATUS=""

# req METHOD PATH [JSON_BODY] [EXTRA_HEADER]
req() {
  local method="$1" path="$2" body="${3:-}" extra="${4:-}"
  local args=(-s -w '\n%{http_code}' -X "$method" "$BASE_URL$path" -H "X-Agent-Api-Key: $API_KEY" -H 'Content-Type: application/json')
  [ -n "$extra" ] && args+=(-H "$extra")
  [ -n "$body" ] && args+=(-d "$body")
  local out; out=$(curl "${args[@]}")
  STATUS=$(echo "$out" | tail -1)
  BODY=$(echo "$out" | sed '$d')
}

# check DESCRIPTION EXPECTED_STATUS [GREP_PATTERN]
check() {
  local desc="$1" expected="$2" pattern="${3:-}"
  if [ "$STATUS" != "$expected" ]; then
    echo "FAIL: $desc — esperado status $expected, veio $STATUS. Body: $(echo "$BODY" | head -c 300)"
    FAIL=1
  elif [ -n "$pattern" ] && ! echo "$BODY" | grep -q "$pattern"; then
    echo "FAIL: $desc — status ok mas body não contém '$pattern'. Body: $(echo "$BODY" | head -c 300)"
    FAIL=1
  else
    echo "ok: $desc"
  fi
}

json() { echo "$BODY" | python3 -c "import json,sys; d=json.load(sys.stdin); print(d$1)" 2>/dev/null; }

### Task 1: ping
req GET /api/agent/ping
check "ping responde" 200 '"module":"agentapi"'

[ "$FAIL" = 0 ] && echo "SMOKE OK" || echo "SMOKE FALHOU"
exit $FAIL
```

Depois: `chmod +x tests/smoke.sh`

`.gitignore`:

```
dev/.env
```

- [ ] **Step 2: Subir o FreeScout dev e ver o teste falhar**

`dev/docker-compose.yml`:

```yaml
services:
  freescout:
    image: nfrastack/freescout:latest
    ports:
      - "8025:80"
    depends_on:
      mariadb:
        condition: service_healthy
    environment:
      DB_HOST: mariadb
      DB_NAME: freescout
      DB_USER: freescout
      DB_PASS: freescout
      APP_URL: http://localhost:8025
      ADMIN_EMAIL: dev@example.com
      ADMIN_PASS: devpassword123
      AGENT_API_KEY: dev-key-123
      AGENT_API_USER_ID: "1"
    volumes:
      - freescout-data:/data
      - ..:/data/Modules/AgentApi
  mariadb:
    image: mariadb
    environment:
      MARIADB_ROOT_PASSWORD: root
      MARIADB_DATABASE: freescout
      MARIADB_USER: freescout
      MARIADB_PASSWORD: freescout
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      interval: 5s
      timeout: 10s
      retries: 15
volumes:
  freescout-data:
```

Run:
```bash
cd dev && docker compose up -d && cd ..
# aguardar healthy (~60s na primeira vez):
until curl -s -o /dev/null http://localhost:8025; do sleep 3; done
tests/smoke.sh
```
Expected: `FAIL: ping responde — esperado status 200, veio 404` (módulo ainda não existe/ativo).

Nota: se `http://localhost:8025` redirecionar para https, investigar env da imagem nfrastack (ex. setar `APP_URL` http já resolve na maioria dos casos; alternativa: seguir redirects não é aceitável — corrigir o env).

- [ ] **Step 3: Criar o esqueleto do módulo**

`module.json`:

```json
{
    "name": "AgentApi",
    "alias": "agentapi",
    "description": "REST API for AI agents (Paperclip) to access FreeScout",
    "version": "1.0.0",
    "detailsUrl": "https://github.com/anisotton/freescout-agent-api",
    "author": "Isotton Corp",
    "authorUrl": "https://isotton.com.br",
    "requiredAppVersion": "1.8.0",
    "license": "MIT",
    "active": 0,
    "order": 0,
    "providers": ["Modules\\AgentApi\\Providers\\AgentApiServiceProvider"],
    "aliases": {},
    "files": ["start.php"],
    "requires": []
}
```

`start.php`:

```php
<?php

if (!app()->routesAreCached()) {
    require __DIR__ . '/Http/routes.php';
}
```

`Providers/AgentApiServiceProvider.php`:

```php
<?php

namespace Modules\AgentApi\Providers;

use Illuminate\Support\ServiceProvider;

class AgentApiServiceProvider extends ServiceProvider
{
    public function boot()
    {
        $this->mergeConfigFrom(__DIR__.'/../Config/config.php', 'agentapi');
    }

    public function register()
    {
    }
}
```

`Config/config.php`:

```php
<?php

return [
    'api_key' => env('AGENT_API_KEY', ''),
    'user_id' => (int) env('AGENT_API_USER_ID', 1),
];
```

`Http/routes.php`:

```php
<?php

Route::group([
    'prefix' => 'api/agent',
    'namespace' => 'Modules\AgentApi\Http\Controllers',
], function () {
    Route::get('/ping', 'PingController@ping');
});
```

`Http/Controllers/PingController.php`:

```php
<?php

namespace Modules\AgentApi\Http\Controllers;

use Illuminate\Routing\Controller;

class PingController extends Controller
{
    public function ping()
    {
        return response()->json(['status' => 'ok', 'module' => 'agentapi']);
    }
}
```

- [ ] **Step 4: Ativar o módulo no container dev e ver o teste passar**

```bash
cd dev
docker compose exec freescout sh -c "cd /www/html && php artisan module:enable AgentApi && php artisan freescout:clear-cache"
cd ..
tests/smoke.sh
```
Expected: `ok: ping responde` + `SMOKE OK`.

Notas para o executor:
- Se `module:enable` reclamar do nome, tentar alias `agentapi`.
- `module:enable` grava `"active": 1` no `module.json` do repo (bind mount). Reverter antes de commitar: `git checkout -- module.json` não serve (perderia outras mudanças) — usar `git add -p` ou editar de volta para `"active": 0`.
- Se o ping der 404 após enable, rodar `docker compose exec freescout sh -c "cd /www/html && php artisan route:clear && php artisan cache:clear"` e conferir `php artisan module:list`.
- Se der 500, ver log: `docker compose exec freescout sh -c "tail -50 /www/html/storage/logs/laravel-*.log"`.

- [ ] **Step 5: Commit**

```bash
git add -A && git commit -m "feat: esqueleto do módulo AgentApi com ambiente dev e ping"
```

---

### Task 2: Middleware de autenticação

**Files:**
- Create: `Http/Middleware/AgentApiAuth.php`
- Modify: `Http/routes.php`

**Interfaces:**
- Produces: grupo de rotas autenticado (todas as rotas das tasks 3–8 entram nele); middleware força `Accept: application/json` (erros 404/422 do Laravel viram JSON).

- [ ] **Step 1: Adicionar testes de auth ao smoke (falhando)**

Acrescentar ao `tests/smoke.sh` antes da linha final `[ "$FAIL" = 0 ]…`:

```bash
### Task 2: auth
req GET /api/agent/mailboxes "" ""
check "mailboxes com chave correta" 200
SAVED_KEY="$API_KEY"; API_KEY="chave-errada"
req GET /api/agent/mailboxes
check "mailboxes com chave errada -> 401" 401
API_KEY="$SAVED_KEY"
STATUS=$(curl -s -o /dev/null -w '%{http_code}' "$BASE_URL/api/agent/mailboxes"); BODY=""
check "mailboxes sem chave -> 401" 401
```

Run: `tests/smoke.sh` — Expected: FAIL (404, rota não existe).

- [ ] **Step 2: Implementar middleware + rota stub de mailboxes**

`Http/Middleware/AgentApiAuth.php`:

```php
<?php

namespace Modules\AgentApi\Http\Middleware;

use Closure;

class AgentApiAuth
{
    public function handle($request, Closure $next)
    {
        // Garante respostas de erro em JSON (404/422/500).
        $request->headers->set('Accept', 'application/json');

        $key = (string) config('agentapi.api_key');
        $provided = (string) $request->header('X-Agent-Api-Key', '');

        if ($key === '' || $provided === '' || !hash_equals($key, $provided)) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        return $next($request);
    }
}
```

`Http/routes.php` (substituir o arquivo inteiro):

```php
<?php

Route::group([
    'prefix' => 'api/agent',
    'namespace' => 'Modules\AgentApi\Http\Controllers',
], function () {
    Route::get('/ping', 'PingController@ping');

    Route::group(['middleware' => \Modules\AgentApi\Http\Middleware\AgentApiAuth::class], function () {
        Route::get('/mailboxes', 'MailboxesController@index');
    });
});
```

`Http/Controllers/MailboxesController.php` (stub mínimo para o teste de auth):

```php
<?php

namespace Modules\AgentApi\Http\Controllers;

use App\Mailbox;
use Illuminate\Routing\Controller;

class MailboxesController extends Controller
{
    public function index()
    {
        return response()->json(['data' => []]);
    }
}
```

- [ ] **Step 3: Rodar e verificar**

```bash
cd dev && docker compose exec freescout sh -c "cd /www/html && php artisan freescout:clear-cache" && cd ..
tests/smoke.sh
```
Expected: todos `ok`, `SMOKE OK`. Se a chave correta der 401: o env `AGENT_API_KEY` não chegou ao PHP (php-fpm pode limpar env). Fallback: adicionar `AGENT_API_KEY=dev-key-123` e `AGENT_API_USER_ID=1` ao `.env` do app dentro do container (`docker compose exec freescout sh -c "grep -q AGENT_API_KEY /www/html/.env || printf 'AGENT_API_KEY=dev-key-123\nAGENT_API_USER_ID=1\n' >> /www/html/.env"`) e limpar cache. **Registrar qual caminho funcionou** — o deploy (Task 9) usa o mesmo.

- [ ] **Step 4: Commit**

```bash
git add -A && git commit -m "feat: middleware de autenticação por API key"
```

---

### Task 3: Format helper + mailboxes + listagem de conversas

**Files:**
- Create: `Http/Format.php`, `Http/Controllers/ConversationsController.php`
- Modify: `Http/Controllers/MailboxesController.php`, `Http/routes.php`, `tests/smoke.sh`

**Interfaces:**
- Produces: `Format::mailbox()`, `Format::conversation()`, `Format::thread()`, `Format::customer()`, `Format::statusName(int): string`, `Format::statusCode(?string): ?int`, `Format::paginated($paginator, callable): array` — usados pelas tasks 4–8. `ConversationsController@index` com filtros `mailbox_id`, `status`, `assignee_id`, `customer_id`, `q`, `page`, `per_page`.

- [ ] **Step 1: Seed de dados dev + testes (falhando)**

Seed (uma vez; idempotente) — criar mailbox de teste via tinker:

```bash
cd dev
cat <<'PHP' | docker compose exec -T freescout sh -c "cd /www/html && php artisan tinker"
$mb = App\Mailbox::firstOrCreate(['email' => 'suporte-dev@example.com'], ['name' => 'Suporte Dev']);
echo "MAILBOX_ID=".$mb->id."\n";
PHP
cd ..
```

Anotar o `MAILBOX_ID` (normalmente `1`). Acrescentar ao `tests/smoke.sh`:

```bash
### Task 3: mailboxes + list conversations
req GET /api/agent/mailboxes
check "lista mailboxes" 200 '"suporte-dev@example.com"'
MAILBOX_ID=$(json "['data'][0]['id']")

req GET "/api/agent/conversations?mailbox_id=$MAILBOX_ID&status=active"
check "lista conversas filtrada" 200 '"meta"'

req GET "/api/agent/conversations?status=invalido"
check "status inválido -> 422" 422
```

Run: `tests/smoke.sh` — Expected: FAIL (mailboxes retorna `[]`; conversations 404).

- [ ] **Step 2: Implementar Format + controllers**

`Http/Format.php`:

```php
<?php

namespace Modules\AgentApi\Http;

use App\Conversation;
use App\Customer;
use App\Mailbox;
use App\Thread;

class Format
{
    public static function mailbox(Mailbox $mailbox)
    {
        return [
            'id' => $mailbox->id,
            'name' => $mailbox->name,
            'email' => $mailbox->email,
        ];
    }

    public static function conversation(Conversation $c)
    {
        return [
            'id' => $c->id,
            'number' => $c->number,
            'subject' => $c->subject,
            'status' => self::statusName((int) $c->status),
            'mailbox_id' => $c->mailbox_id,
            'customer_id' => $c->customer_id,
            'customer_email' => $c->customer_email,
            'assignee_id' => $c->user_id,
            'threads_count' => $c->threads_count,
            'last_reply_at' => (string) $c->last_reply_at,
            'created_at' => (string) $c->created_at,
        ];
    }

    public static function thread(Thread $t)
    {
        return [
            'id' => $t->id,
            'type' => self::threadTypeName((int) $t->type),
            'body' => $t->body,
            'from' => $t->from,
            'to' => $t->getToArray(),
            'cc' => $t->getCcArray(),
            'author' => $t->created_by_user_id
                ? ['kind' => 'user', 'id' => $t->created_by_user_id]
                : ['kind' => 'customer', 'id' => $t->created_by_customer_id],
            'created_at' => (string) $t->created_at,
        ];
    }

    public static function customer(Customer $customer)
    {
        return [
            'id' => $customer->id,
            'first_name' => $customer->first_name,
            'last_name' => $customer->last_name,
            'company' => $customer->company,
            'emails' => $customer->emails()->pluck('email')->toArray(),
            'created_at' => (string) $customer->created_at,
        ];
    }

    public static function statusName($status)
    {
        $map = [
            Conversation::STATUS_ACTIVE => 'active',
            Conversation::STATUS_PENDING => 'pending',
            Conversation::STATUS_CLOSED => 'closed',
            Conversation::STATUS_SPAM => 'spam',
        ];

        return isset($map[$status]) ? $map[$status] : (string) $status;
    }

    public static function statusCode($name)
    {
        $map = [
            'active' => Conversation::STATUS_ACTIVE,
            'pending' => Conversation::STATUS_PENDING,
            'closed' => Conversation::STATUS_CLOSED,
            'spam' => Conversation::STATUS_SPAM,
        ];

        return isset($map[$name]) ? $map[$name] : null;
    }

    public static function threadTypeName($type)
    {
        $map = [
            Thread::TYPE_CUSTOMER => 'customer',
            Thread::TYPE_MESSAGE => 'message',
            Thread::TYPE_NOTE => 'note',
        ];

        return isset($map[$type]) ? $map[$type] : (string) $type;
    }

    public static function paginated($paginator, callable $formatter)
    {
        return [
            'data' => array_map($formatter, $paginator->items()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }

    public static function perPage($request)
    {
        return max(1, min(100, (int) $request->input('per_page', 25)));
    }
}
```

`Http/Controllers/MailboxesController.php` (substituir `index`):

```php
<?php

namespace Modules\AgentApi\Http\Controllers;

use App\Mailbox;
use Illuminate\Routing\Controller;
use Modules\AgentApi\Http\Format;

class MailboxesController extends Controller
{
    public function index()
    {
        $mailboxes = Mailbox::orderBy('id')->get()->map(function ($m) {
            return Format::mailbox($m);
        })->values()->toArray();

        return response()->json(['data' => $mailboxes]);
    }
}
```

`Http/Controllers/ConversationsController.php`:

```php
<?php

namespace Modules\AgentApi\Http\Controllers;

use App\Conversation;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\AgentApi\Http\Format;

class ConversationsController extends Controller
{
    public function index(Request $request)
    {
        $query = Conversation::where('state', Conversation::STATE_PUBLISHED);

        if ($request->filled('mailbox_id')) {
            $query->where('mailbox_id', (int) $request->input('mailbox_id'));
        }
        if ($request->filled('customer_id')) {
            $query->where('customer_id', (int) $request->input('customer_id'));
        }
        if ($request->filled('assignee_id')) {
            $query->where('user_id', (int) $request->input('assignee_id'));
        }
        if ($request->filled('status')) {
            $code = Format::statusCode($request->input('status'));
            if ($code === null) {
                return response()->json(['error' => 'status inválido: use active|pending|closed|spam'], 422);
            }
            $query->where('status', $code);
        }
        if ($request->filled('q')) {
            $q = $request->input('q');
            $query->where(function ($sub) use ($q) {
                $sub->where('subject', 'like', '%'.$q.'%')
                    ->orWhere('customer_email', 'like', '%'.$q.'%');
                if (ctype_digit($q)) {
                    $sub->orWhere('number', (int) $q);
                }
            });
        }

        $paginator = $query->orderBy('last_reply_at', 'desc')
            ->paginate(Format::perPage($request));

        return response()->json(Format::paginated($paginator, function ($c) {
            return Format::conversation($c);
        }));
    }
}
```

`Http/routes.php` — adicionar dentro do grupo autenticado:

```php
        Route::get('/conversations', 'ConversationsController@index');
```

- [ ] **Step 3: Rodar e verificar**

```bash
cd dev && docker compose exec freescout sh -c "cd /www/html && php artisan freescout:clear-cache" && cd .. && tests/smoke.sh
```
Expected: `SMOKE OK`.

- [ ] **Step 4: Commit**

```bash
git add -A && git commit -m "feat: mailboxes e listagem de conversas com filtros"
```

---

### Task 4: Detalhe de conversa com threads

**Files:**
- Modify: `Http/Controllers/ConversationsController.php`, `Http/routes.php`, `tests/smoke.sh`

**Interfaces:**
- Consumes: `Format::conversation/thread`.
- Produces: `GET /api/agent/conversations/{id}` → `{data: {…conversation, threads: […]}}`; 404 JSON se não existe.

- [ ] **Step 1: Testes (falhando)** — acrescentar ao smoke:

```bash
### Task 4: conversation detail
req GET /api/agent/conversations/999999
check "conversa inexistente -> 404" 404
```

(O teste de detalhe com threads reais vem na Task 5, que cria a conversa.) Run: Expected FAIL (rota 404 genérica é HTML? Não — com middleware Accept json, mas rota nem existe: 404 do Laravel. O check passa por status mas é rota errada; para garantir, o check exige body JSON `{"error"` — ver abaixo). Usar:

```bash
check "conversa inexistente -> 404" 404 '"error"'
```

- [ ] **Step 2: Implementar** — adicionar ao `ConversationsController`:

```php
    public function show($id)
    {
        $conversation = Conversation::where('state', Conversation::STATE_PUBLISHED)->find($id);
        if (!$conversation) {
            return response()->json(['error' => 'Conversa não encontrada'], 404);
        }

        $threads = $conversation->threads()
            ->whereIn('type', [\App\Thread::TYPE_CUSTOMER, \App\Thread::TYPE_MESSAGE, \App\Thread::TYPE_NOTE])
            ->where('state', \App\Thread::STATE_PUBLISHED)
            ->orderBy('created_at')
            ->get()
            ->map(function ($t) {
                return Format::thread($t);
            })->values()->toArray();

        $data = Format::conversation($conversation);
        $data['threads'] = $threads;

        return response()->json(['data' => $data]);
    }
```

Rota: `Route::get('/conversations/{id}', 'ConversationsController@show');`

- [ ] **Step 3: Rodar** — clear-cache + `tests/smoke.sh` → `SMOKE OK`.

- [ ] **Step 4: Commit** — `git add -A && git commit -m "feat: detalhe de conversa com threads"`

---

### Task 5: Criar conversa

**Files:**
- Modify: `Http/Controllers/ConversationsController.php`, `Http/routes.php`, `tests/smoke.sh`

**Interfaces:**
- Produces: `POST /api/agent/conversations` body `{mailbox_id, subject, body, customer_email, customer_name?, assignee_id?, status?}` → 201 `{data: conversation}`. **Dispara e-mail real ao cliente** (em dev sem SMTP o job de envio falha silenciosamente — ok).

- [ ] **Step 1: Testes (falhando)** — acrescentar:

```bash
### Task 5: create conversation
req POST /api/agent/conversations '{"mailbox_id": '"$MAILBOX_ID"', "subject": "Teste smoke", "body": "<p>Olá do smoke test</p>", "customer_email": "cliente-smoke@example.com", "customer_name": "Cliente Smoke"}'
check "cria conversa" 201 '"subject":"Teste smoke"'
CONV_ID=$(json "['data']['id']")

req GET "/api/agent/conversations/$CONV_ID"
check "detalhe traz thread" 200 '"Olá do smoke test"'

req POST /api/agent/conversations '{"mailbox_id": 999999, "subject": "x", "body": "x", "customer_email": "x@example.com"}'
check "mailbox inexistente -> 422" 422
```

- [ ] **Step 2: Implementar** — adicionar ao `ConversationsController` (novos imports no topo: `use App\Customer; use App\Mailbox; use App\Thread;`):

```php
    public function store(Request $request)
    {
        $this->validate($request, [
            'mailbox_id' => 'required|integer',
            'subject' => 'required|string|max:998',
            'body' => 'required|string',
            'customer_email' => 'required|email',
            'customer_name' => 'nullable|string',
            'assignee_id' => 'nullable|integer',
            'status' => 'nullable|in:active,pending,closed',
        ]);

        if (!Mailbox::find($request->input('mailbox_id'))) {
            return response()->json(['error' => 'mailbox_id inexistente'], 422);
        }

        $customer_data = [];
        if ($request->filled('customer_name')) {
            $parts = explode(' ', trim($request->input('customer_name')), 2);
            $customer_data['first_name'] = $parts[0];
            if (!empty($parts[1])) {
                $customer_data['last_name'] = $parts[1];
            }
        }
        $customer = Customer::create($request->input('customer_email'), $customer_data);
        if (!$customer) {
            return response()->json(['error' => 'customer_email inválido'], 422);
        }

        $data = [
            'type' => Conversation::TYPE_EMAIL,
            'subject' => $request->input('subject'),
            'mailbox_id' => (int) $request->input('mailbox_id'),
            'source_type' => Conversation::SOURCE_TYPE_API,
            'user_id' => $request->input('assignee_id'),
        ];
        if ($request->filled('status')) {
            $data['status'] = Format::statusCode($request->input('status'));
        }

        $threads = [[
            'type' => Thread::TYPE_MESSAGE,
            'body' => $request->input('body'),
            'created_by_user_id' => (int) config('agentapi.user_id'),
            'user_id' => $request->input('assignee_id'),
        ]];

        $result = Conversation::create($data, $threads, $customer);
        if (!$result) {
            return response()->json(['error' => 'Falha ao criar conversa'], 500);
        }

        return response()->json(['data' => Format::conversation($result['conversation'])], 201);
    }
```

Rota: `Route::post('/conversations', 'ConversationsController@store');`

Nota: `$this->validate()` precisa do trait `ValidatesRequests` — em Laravel 5.5 `Illuminate\Routing\Controller` não o inclui por padrão. Adicionar na classe:

```php
use Illuminate\Foundation\Validation\ValidatesRequests;

class ConversationsController extends Controller
{
    use ValidatesRequests;
```

(Como o middleware força `Accept: application/json`, falha de validação retorna 422 JSON automaticamente.)

- [ ] **Step 3: Rodar** — clear-cache + smoke → `SMOKE OK`. Verificar também na UI dev (`http://localhost:8025`, login `dev@example.com`/`devpassword123`) que a conversa aparece na mailbox.

- [ ] **Step 4: Commit** — `git add -A && git commit -m "feat: criação de conversa via API"`

---

### Task 6: Reply + nota interna

**Files:**
- Modify: `Http/Controllers/ConversationsController.php`, `Http/routes.php`, `tests/smoke.sh`

**Interfaces:**
- Produces: `POST /conversations/{id}/reply` body `{body, status?, cc?, bcc?}` → 201 `{data: thread}` (**envia e-mail ao cliente**; status default do core: pending). `POST /conversations/{id}/note` body `{body}` → 201 (não envia e-mail).

- [ ] **Step 1: Testes (falhando)** — acrescentar:

```bash
### Task 6: reply + note
req POST "/api/agent/conversations/$CONV_ID/reply" '{"body": "<p>Resposta do agente</p>"}'
check "reply na conversa" 201 '"type":"message"'

req POST "/api/agent/conversations/$CONV_ID/note" '{"body": "Nota interna do agente"}'
check "nota interna" 201 '"type":"note"'

req POST "/api/agent/conversations/$CONV_ID/reply" '{}'
check "reply sem body -> 422" 422

req GET "/api/agent/conversations/$CONV_ID"
check "detalhe contém nota" 200 '"Nota interna do agente"'
```

- [ ] **Step 2: Implementar** — adicionar ao `ConversationsController`:

```php
    public function reply(Request $request, $id)
    {
        return $this->addThread($request, $id, Thread::TYPE_MESSAGE);
    }

    public function note(Request $request, $id)
    {
        return $this->addThread($request, $id, Thread::TYPE_NOTE);
    }

    private function addThread(Request $request, $id, $type)
    {
        $this->validate($request, [
            'body' => 'required|string',
            'status' => 'nullable|in:active,pending,closed',
            'cc' => 'nullable|array',
            'bcc' => 'nullable|array',
        ]);

        $conversation = Conversation::where('state', Conversation::STATE_PUBLISHED)->find($id);
        if (!$conversation) {
            return response()->json(['error' => 'Conversa não encontrada'], 404);
        }

        $data = [
            'type' => $type,
            'body' => $request->input('body'),
            'created_by_user_id' => (int) config('agentapi.user_id'),
        ];
        if ($type === Thread::TYPE_MESSAGE) {
            if ($request->filled('status')) {
                $data['status'] = Format::statusCode($request->input('status'));
            }
            if ($request->filled('cc')) {
                $data['cc'] = $request->input('cc');
            }
            if ($request->filled('bcc')) {
                $data['bcc'] = $request->input('bcc');
            }
        }

        $thread = Thread::createExtended($data, $conversation, $conversation->customer);
        if (!$thread) {
            return response()->json(['error' => 'Falha ao criar thread'], 500);
        }

        return response()->json(['data' => Format::thread($thread)], 201);
    }
```

Rotas:

```php
        Route::post('/conversations/{id}/reply', 'ConversationsController@reply');
        Route::post('/conversations/{id}/note', 'ConversationsController@note');
```

- [ ] **Step 3: Rodar** — clear-cache + smoke → `SMOKE OK`. Na UI dev, conferir que reply aparece como mensagem do usuário admin e nota como nota amarela.

- [ ] **Step 4: Commit** — `git add -A && git commit -m "feat: reply e nota interna via API"`

---

### Task 7: PATCH status/assignee

**Files:**
- Modify: `Http/Controllers/ConversationsController.php`, `Http/routes.php`, `tests/smoke.sh`

**Interfaces:**
- Produces: `PATCH /conversations/{id}` body `{status?}` e/ou `{assignee_id?}` (`assignee_id: null` desatribui) → 200 `{data: conversation}`. Dispara `ConversationStatusChanged`/`ConversationUserChanged` como a UI.

- [ ] **Step 1: Testes (falhando)** — acrescentar:

```bash
### Task 7: patch status/assignee
req PATCH "/api/agent/conversations/$CONV_ID" '{"status": "closed"}'
check "fecha conversa" 200 '"status":"closed"'

req PATCH "/api/agent/conversations/$CONV_ID" '{"assignee_id": 1}'
check "atribui conversa" 200 '"assignee_id":1'

req PATCH "/api/agent/conversations/$CONV_ID" '{"assignee_id": null}'
check "desatribui conversa" 200 '"assignee_id":null'

req PATCH "/api/agent/conversations/$CONV_ID" '{"status": "banana"}'
check "status inválido no patch -> 422" 422
```

- [ ] **Step 2: Implementar** — adicionar ao `ConversationsController` (imports: `use App\Events\ConversationStatusChanged; use App\Events\ConversationUserChanged; use App\User;`):

```php
    public function update(Request $request, $id)
    {
        $this->validate($request, [
            'status' => 'nullable|in:active,pending,closed,spam',
            'assignee_id' => 'nullable|integer',
        ]);

        $conversation = Conversation::where('state', Conversation::STATE_PUBLISHED)->find($id);
        if (!$conversation) {
            return response()->json(['error' => 'Conversa não encontrada'], 404);
        }

        $api_user = User::find((int) config('agentapi.user_id'));

        if ($request->filled('status')) {
            $conversation->setStatus(Format::statusCode($request->input('status')), $api_user);
            $conversation->save();
            event(new ConversationStatusChanged($conversation));
        }

        if ($request->exists('assignee_id')) {
            $assignee_id = $request->input('assignee_id');
            if ($assignee_id !== null && !User::find((int) $assignee_id)) {
                return response()->json(['error' => 'assignee_id inexistente'], 422);
            }
            $conversation->setUser($assignee_id === null ? -1 : (int) $assignee_id);
            $conversation->save();
            if ($api_user) {
                event(new ConversationUserChanged($conversation, $api_user));
            }
        }

        return response()->json(['data' => Format::conversation($conversation->fresh())]);
    }
```

Rota: `Route::patch('/conversations/{id}', 'ConversationsController@update');`

Nota Laravel 5.5: `$request->exists('assignee_id')` detecta presença da chave mesmo com valor `null` (o método `has()` do 5.5 falharia com null).

- [ ] **Step 3: Rodar** — clear-cache + smoke → `SMOKE OK`.

- [ ] **Step 4: Commit** — `git add -A && git commit -m "feat: alteração de status e assignee via API"`

---

### Task 8: Customers

**Files:**
- Create: `Http/Controllers/CustomersController.php`
- Modify: `Http/routes.php`, `tests/smoke.sh`

**Interfaces:**
- Produces: `GET /customers?q=|email=` (busca), `POST /customers` `{email, first_name?, last_name?, company?}` (upsert por e-mail, 201), `PUT /customers/{id}` (atualiza perfil), `GET /customers/{id}/conversations`.

- [ ] **Step 1: Testes (falhando)** — acrescentar:

```bash
### Task 8: customers
req POST /api/agent/customers '{"email": "novo-cliente@example.com", "first_name": "Novo", "last_name": "Cliente"}'
check "cria cliente" 201 '"novo-cliente@example.com"'
CUSTOMER_ID=$(json "['data']['id']")

req GET "/api/agent/customers?q=novo-cliente"
check "busca cliente por email" 200 '"novo-cliente@example.com"'

req PUT "/api/agent/customers/$CUSTOMER_ID" '{"company": "Isotton"}'
check "atualiza cliente" 200 '"company":"Isotton"'

req GET "/api/agent/customers/999999/conversations"
check "cliente inexistente -> 404" 404

req GET "/api/agent/customers/$CUSTOMER_ID/conversations"
check "histórico do cliente" 200 '"meta"'

req POST /api/agent/customers '{"email": "não-é-email"}'
check "email inválido -> 422" 422
```

- [ ] **Step 2: Implementar**

`Http/Controllers/CustomersController.php`:

```php
<?php

namespace Modules\AgentApi\Http\Controllers;

use App\Conversation;
use App\Customer;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\AgentApi\Http\Format;

class CustomersController extends Controller
{
    use ValidatesRequests;

    public function index(Request $request)
    {
        $query = Customer::select('customers.*')->distinct()
            ->leftJoin('emails', 'emails.customer_id', '=', 'customers.id');

        if ($request->filled('email')) {
            $query->where('emails.email', $request->input('email'));
        } elseif ($request->filled('q')) {
            $q = $request->input('q');
            $query->where(function ($sub) use ($q) {
                $sub->where('emails.email', 'like', '%'.$q.'%')
                    ->orWhere('customers.first_name', 'like', '%'.$q.'%')
                    ->orWhere('customers.last_name', 'like', '%'.$q.'%')
                    ->orWhere('customers.company', 'like', '%'.$q.'%');
            });
        }

        $paginator = $query->orderBy('customers.id')->paginate(Format::perPage($request));

        return response()->json(Format::paginated($paginator, function ($c) {
            return Format::customer($c);
        }));
    }

    public function store(Request $request)
    {
        $this->validate($request, [
            'email' => 'required|email',
            'first_name' => 'nullable|string|max:255',
            'last_name' => 'nullable|string|max:255',
            'company' => 'nullable|string|max:255',
        ]);

        $customer = Customer::create(
            $request->input('email'),
            $request->only(['first_name', 'last_name', 'company'])
        );
        if (!$customer) {
            return response()->json(['error' => 'email inválido'], 422);
        }

        return response()->json(['data' => Format::customer($customer)], 201);
    }

    public function update(Request $request, $id)
    {
        $this->validate($request, [
            'first_name' => 'nullable|string|max:255',
            'last_name' => 'nullable|string|max:255',
            'company' => 'nullable|string|max:255',
        ]);

        $customer = Customer::find($id);
        if (!$customer) {
            return response()->json(['error' => 'Cliente não encontrado'], 404);
        }

        $customer->setData($request->only(['first_name', 'last_name', 'company']), true, true);

        return response()->json(['data' => Format::customer($customer->fresh())]);
    }

    public function conversations(Request $request, $id)
    {
        $customer = Customer::find($id);
        if (!$customer) {
            return response()->json(['error' => 'Cliente não encontrado'], 404);
        }

        $paginator = Conversation::where('customer_id', $customer->id)
            ->where('state', Conversation::STATE_PUBLISHED)
            ->orderBy('last_reply_at', 'desc')
            ->paginate(Format::perPage($request));

        return response()->json(Format::paginated($paginator, function ($c) {
            return Format::conversation($c);
        }));
    }
}
```

Rotas:

```php
        Route::get('/customers', 'CustomersController@index');
        Route::post('/customers', 'CustomersController@store');
        Route::put('/customers/{id}', 'CustomersController@update');
        Route::get('/customers/{id}/conversations', 'CustomersController@conversations');
```

- [ ] **Step 3: Rodar** — clear-cache + smoke → `SMOKE OK` (suite completa das tasks 1–8).

- [ ] **Step 4: Commit** — `git add -A && git commit -m "feat: endpoints de clientes"`

---

### Task 9: README + deploy em produção

**Files:**
- Create: `README.md`, `scripts/deploy.sh`
- Modify: `module.json` (garantir `"active": 0` commitado)

**Interfaces:**
- Consumes: caminho de env que funcionou na Task 2 (Coolify env vs `.env` do app).
- Produces: módulo ativo em produção respondendo em `https://support.isotton.com.br/api/agent/*`; chave de produção salva em `/home/anisotton/IsottonCorp/util/acessos.txt`; usuário FreeScout "Agente IA" criado; `AGENT_API_USER_ID` apontando para ele.

- [ ] **Step 1: Escrever `scripts/deploy.sh`**

```bash
#!/usr/bin/env bash
# Deploy do módulo AgentApi para produção.
# Uso: scripts/deploy.sh
set -euo pipefail

SERVER=root@38.242.232.132
CONTAINER=freescout-v11sns1lgwqcmbsndstiutbc
VOLUME_DIR=/var/lib/docker/volumes/v11sns1lgwqcmbsndstiutbc_freescout-data/_data
DEST="$VOLUME_DIR/Modules/AgentApi"
REPO_DIR="$(cd "$(dirname "$0")/.." && pwd)"

echo "==> Sincronizando módulo para $SERVER:$DEST"
ssh "$SERVER" "mkdir -p $DEST"
rsync -az --delete \
  --exclude '.git' --exclude 'dev' --exclude 'docs' --exclude 'tests' --exclude 'scripts' --exclude 'skill' \
  "$REPO_DIR/" "$SERVER:$DEST/"

echo "==> Ajustando dono dos arquivos"
ssh "$SERVER" "chown -R \$(stat -c '%u:%g' $VOLUME_DIR/Modules) $DEST"

echo "==> Ativando módulo e limpando caches"
ssh "$SERVER" "docker exec $CONTAINER sh -c 'cd /www/html && php artisan module:enable AgentApi && php artisan freescout:clear-cache'"

echo "==> Ping"
curl -s https://support.isotton.com.br/api/agent/ping
echo
echo "Deploy concluído."
```

`chmod +x scripts/deploy.sh`. Conferir que `module.json` está com `"active": 0` no git.

- [ ] **Step 2: Gerar chave e configurar produção**

```bash
KEY="fsk_$(openssl rand -hex 32)"; echo "$KEY"
```

Configurar no caminho que funcionou na Task 2 — preferência: envs no Coolify (serviço `v11sns1lgwqcmbsndstiutbc`, via dashboard ou MCP `bulk_env_update`): `AGENT_API_KEY=$KEY`, `AGENT_API_USER_ID=<id do passo 3>` + restart do serviço. Se em dev o env não chegou ao PHP, usar o fallback `.env`:

```bash
ssh root@38.242.232.132 "docker exec freescout-v11sns1lgwqcmbsndstiutbc sh -c 'grep -q AGENT_API_KEY /www/html/.env || printf \"AGENT_API_KEY=$KEY\nAGENT_API_USER_ID=<ID>\n\" >> /www/html/.env'"
```

Registrar a chave em `/home/anisotton/IsottonCorp/util/acessos.txt` (append, seção FreeScout Agent API).

- [ ] **Step 3: Criar usuário "Agente IA" em produção**

```bash
ssh root@38.242.232.132 "docker exec freescout-v11sns1lgwqcmbsndstiutbc sh -c 'cd /www/html && php artisan freescout:create-user --help'"
```

Criar com role user, e-mail `ai-agent@isotton.com.br`, nome "Agente IA" (flags conforme o help; se o comando for interativo, usar tinker via stdin como no seed da Task 3). Anotar o ID retornado → é o `AGENT_API_USER_ID` do Step 2. Garantir que o usuário tem acesso à(s) mailbox(es) (na UI: Manage → Mailboxes → Permissions, ou via tinker `$mb->users()->attach($user_id)` — verificar relação exata no fonte antes).

- [ ] **Step 4: Deploy e smoke em produção**

```bash
scripts/deploy.sh
BASE_URL=https://support.isotton.com.br API_KEY="$KEY" bash -c '
  source /dev/stdin <<EOF
$(sed -n "/^req()/,/^}/p; /^check()/,/^}/p" tests/smoke.sh)
EOF
  req GET /api/agent/ping; check "ping prod" 200 agentapi
  req GET /api/agent/mailboxes; check "mailboxes prod auth" 200
  API_KEY=errada; req GET /api/agent/mailboxes; check "prod 401" 401
'
```

(Se o one-liner acima for frágil, simplesmente rodar os três curl manualmente e conferir status.) **Não** criar conversa de teste em produção ainda — validação de escrita em produção usa o e-mail do Anderson: criar UMA conversa de teste na mailbox real com `customer_email: anderson@isotton.com.br`, body identificando ser teste, depois reply e nota nela, PATCH closed. Confirmar que os e-mails chegaram (perguntar ao Anderson ou verificar Send Log na UI).

- [ ] **Step 5: Escrever README.md**

Conteúdo: o que é o módulo, tabela de endpoints (copiar da spec `docs/superpowers/specs/2026-07-05-freescout-agent-api-design.md`), exemplos curl de cada endpoint, dev local (compose up + enable + smoke), deploy (`scripts/deploy.sh` + envs), troubleshooting (clear-cache, logs, env não chega ao PHP → fallback `.env`).

- [ ] **Step 6: Commit + push**

```bash
git add -A && git commit -m "feat: script de deploy e README" && git push origin main
```

---

### Task 10: Skill `freescout` no Paperclip

**Files:**
- Create: `skill/SKILL.md`

**Interfaces:**
- Consumes: chave de produção (Task 9), endpoints implementados.
- Produces: company skill `freescout` registrada na Isotton Corp (sem atribuição a agentes).

- [ ] **Step 1: Escrever `skill/SKILL.md`**

```markdown
---
name: freescout
description: Acessa o FreeScout (help desk) da Isotton Corp via API — ler conversas/tickets de suporte, responder clientes, criar conversas, notas internas, mudar status/assignee e gerenciar clientes. Use quando a tarefa envolver suporte ao cliente, tickets, ou o FreeScout.
---

# FreeScout Agent API

Help desk da Isotton Corp: https://support.isotton.com.br

## Autenticação

Todas as chamadas (exceto `/ping`) exigem o header `X-Agent-Api-Key`.

- Base URL: `https://support.isotton.com.br/api/agent`
- API key: `<KEY_DE_PRODUCAO>`

Exemplo:

​```bash
curl -s -H 'X-Agent-Api-Key: <KEY_DE_PRODUCAO>' \
  'https://support.isotton.com.br/api/agent/conversations?status=active'
​```

## Regras (IMPORTANTE)

- **`POST /conversations` e `POST /conversations/{id}/reply` enviam e-mail REAL ao cliente.** Revise o conteúdo antes. Na dúvida, registre uma nota interna e peça revisão.
- Use `POST /conversations/{id}/note` para raciocínio/registro interno — nunca reply.
- Nunca use status `spam` sem certeza absoluta.
- Escreva respostas a clientes em português profissional, assinadas como "Equipe Isotton".

## Endpoints

| Método | Rota | Descrição |
|---|---|---|
| GET | `/mailboxes` | Lista mailboxes |
| GET | `/conversations` | Filtros: `mailbox_id`, `status` (active\|pending\|closed\|spam), `assignee_id`, `customer_id`, `q`, `page`, `per_page` |
| GET | `/conversations/{id}` | Conversa + threads completas |
| POST | `/conversations` | `{mailbox_id, subject, body(HTML), customer_email, customer_name?, assignee_id?, status?}` — envia e-mail |
| POST | `/conversations/{id}/reply` | `{body(HTML), status?, cc?, bcc?}` — envia e-mail; status default vira `pending` |
| POST | `/conversations/{id}/note` | `{body}` — nota interna, sem e-mail |
| PATCH | `/conversations/{id}` | `{status?}` e/ou `{assignee_id?}` (`null` desatribui) |
| GET | `/customers` | `?q=` (nome/email/empresa) ou `?email=` exato |
| POST | `/customers` | `{email, first_name?, last_name?, company?}` — upsert por e-mail |
| PUT | `/customers/{id}` | `{first_name?, last_name?, company?}` |
| GET | `/customers/{id}/conversations` | Histórico do cliente |

Respostas: `{data: …}` (listas incluem `meta` com paginação). Erros: `401` chave inválida, `404` não encontrado, `422` validação (`{errors: {...}}` ou `{error: "..."}`).

## Fluxo típico de suporte

1. `GET /conversations?status=active&mailbox_id=1` — ver fila
2. `GET /conversations/{id}` — ler thread completa
3. Se precisar de contexto: `GET /customers/{id}/conversations`
4. Responder: `POST /conversations/{id}/reply` (revisar texto antes!)
5. Fechar: `PATCH /conversations/{id}` com `{"status": "closed"}`

Código-fonte do módulo: https://github.com/anisotton/freescout-agent-api
```

Substituir `<KEY_DE_PRODUCAO>` pela chave real da Task 9 (e remover os zero-width escapes dos code fences internos, se usados).

- [ ] **Step 2: Instalar no Paperclip**

1. Copiar para o Lyra:
```bash
ssh anisotton@dashboard.lyra 'mkdir -p ~/.paperclip/instances/default/companies/c282c1b4-cc48-404d-a349-b89e776b79b8/codex-home/skills/freescout'
scp skill/SKILL.md anisotton@dashboard.lyra:~/.paperclip/instances/default/companies/c282c1b4-cc48-404d-a349-b89e776b79b8/codex-home/skills/freescout/SKILL.md
```
2. Descobrir o contrato exato de instalação: `ssh anisotton@dashboard.lyra 'cat ~/.paperclip/instances/default/companies/*/codex-home/skills/paperclip*/references/company-skills.md 2>/dev/null'` (se não existir, inspecionar shape via `GET https://dashboard.lyra/api/companies/c282c1b4-cc48-404d-a349-b89e776b79b8/skills` e tentar `POST` no mesmo endpoint com `{"sourceType": "local_path", "sourceLocator": "<path acima>"}`, header `Authorization: Bearer <PAPERCLIP_API_KEY — ver util/acessos.txt>`, `-k`).
3. Verificar: `GET /api/companies/c282c1b4-cc48-404d-a349-b89e776b79b8/skills` deve listar `freescout`. **Não atribuir a nenhum agente** (`attachedAgentCount` fica 0).

- [ ] **Step 3: Verificação final**

- `curl` de produção: ping 200, mailboxes 200 com chave, 401 sem.
- Skill listada na company via API (e visível no dashboard `http://dashboard.lyra`).
- Conversa de teste criada na Task 9 fechada e validada por Anderson.

- [ ] **Step 4: Commit + push**

```bash
git add -A && git commit -m "feat: skill freescout para agentes Paperclip" && git push origin main
```

---

## Self-Review (executada em 2026-07-05)

- **Cobertura da spec:** mailboxes ✔ (T3), listar/filtrar ✔ (T3), detalhe ✔ (T4), criar ✔ (T5), reply ✔ (T6), nota ✔ (T6), PATCH ✔ (T7), customers ✔ (T8), deploy ✔ (T9), skill sem atribuição ✔ (T10), smoke prod ✔ (T9), 401 ✔ (T2/T9).
- **Placeholders:** `<KEY_DE_PRODUCAO>`/`<ID>` são valores gerados em runtime na Task 9 — instrução de substituição explícita. Sem TBDs.
- **Consistência de tipos:** `Format::*` definidos na T3 e usados nas T4–T8 com as mesmas assinaturas; `addThread` privado usado por reply/note na mesma task.
```
