#!/usr/bin/env bash
# Smoke tests da AgentApi. Uso: BASE_URL=http://localhost:8035 API_KEY=dev-key-123 tests/smoke.sh
set -uo pipefail

BASE_URL="${BASE_URL:-http://localhost:8035}"
API_KEY="${API_KEY:-dev-key-123}"
FAIL=0
BODY=""
STATUS=""

# req METHOD PATH [JSON_BODY]
req() {
  local method="$1" path="$2" body="${3:-}"
  local args=(-s -w '\n%{http_code}' -X "$method" "$BASE_URL$path" -H "X-Agent-Api-Key: $API_KEY" -H 'Content-Type: application/json')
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

### Task 2: auth
req GET /api/agent/mailboxes
check "mailboxes com chave correta" 200
SAVED_KEY="$API_KEY"; API_KEY="chave-errada"
req GET /api/agent/mailboxes
check "mailboxes com chave errada -> 401" 401
API_KEY="$SAVED_KEY"
STATUS=$(curl -s -o /dev/null -w '%{http_code}' "$BASE_URL/api/agent/mailboxes"); BODY=""
check "mailboxes sem chave -> 401" 401

### Task 3: mailboxes + list conversations
req GET /api/agent/mailboxes
check "lista mailboxes" 200 '"suporte-dev@example.com"'
MAILBOX_ID=$(json "['data'][0]['id']")

req GET "/api/agent/conversations?mailbox_id=$MAILBOX_ID&status=active"
check "lista conversas filtrada" 200 '"meta"'

req GET "/api/agent/conversations?status=invalido"
check "status inválido -> 422" 422

### Task 4: conversation detail
req GET /api/agent/conversations/999999
check "conversa inexistente -> 404" 404 '"error"'

### Task 5: create conversation
req POST /api/agent/conversations '{"mailbox_id": '"$MAILBOX_ID"', "subject": "Teste smoke", "body": "<p>Olá do smoke test</p>", "customer_email": "cliente-smoke@example.com", "customer_name": "Cliente Smoke"}'
check "cria conversa" 201 '"subject":"Teste smoke"'
CONV_ID=$(json "['data']['id']")

req GET "/api/agent/conversations/$CONV_ID"
check "detalhe traz thread" 200 'do smoke test'

req POST /api/agent/conversations '{"mailbox_id": 999999, "subject": "x", "body": "x", "customer_email": "x@example.com"}'
check "mailbox inexistente -> 422" 422

### Task 6: reply + note
req POST "/api/agent/conversations/$CONV_ID/reply" '{"body": "<p>Resposta do agente</p>"}'
check "reply na conversa" 201 '"type":"message"'

req POST "/api/agent/conversations/$CONV_ID/note" '{"body": "Nota interna do agente"}'
check "nota interna" 201 '"type":"note"'

req POST "/api/agent/conversations/$CONV_ID/reply" '{}'
check "reply sem body -> 422" 422

req GET "/api/agent/conversations/$CONV_ID"
check "detalhe contém nota" 200 'Nota interna do agente'

### Task 7: patch status/assignee
req PATCH "/api/agent/conversations/$CONV_ID" '{"status": "closed"}'
check "fecha conversa" 200 '"status":"closed"'

req PATCH "/api/agent/conversations/$CONV_ID" '{"assignee_id": 1}'
check "atribui conversa" 200 '"assignee_id":1'

req PATCH "/api/agent/conversations/$CONV_ID" '{"assignee_id": null}'
check "desatribui conversa" 200 '"assignee_id":null'

req PATCH "/api/agent/conversations/$CONV_ID" '{"status": "banana"}'
check "status inválido no patch -> 422" 422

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

[ "$FAIL" = 0 ] && echo "SMOKE OK" || echo "SMOKE FALHOU"
exit $FAIL
