---
name: freescout
description: Acessa o FreeScout (help desk) da Isotton Corp via API — ler conversas/tickets de suporte, responder clientes, criar conversas, notas internas, mudar status/assignee e gerenciar clientes. Use quando a tarefa envolver suporte ao cliente, tickets, ou o FreeScout.
---

# FreeScout Agent API

Help desk da Isotton Corp: https://support.isotton.com.br

## Autenticação

Todas as chamadas (exceto `/ping`) exigem o header `X-Agent-Api-Key`.

- Base URL: `https://support.isotton.com.br/api/agent`
- API key: `<AGENT_API_KEY>`

Exemplo:

```bash
curl -s -H 'X-Agent-Api-Key: <AGENT_API_KEY>' \
  'https://support.isotton.com.br/api/agent/conversations?status=active'
```

## Regras (IMPORTANTE)

- **`POST /conversations` e `POST /conversations/{id}/reply` enviam e-mail REAL ao cliente.** Revise o conteúdo antes de enviar. Na dúvida, registre uma nota interna e peça revisão a um humano.
- Use `POST /conversations/{id}/note` para raciocínio/registro interno — nunca reply.
- Nunca use status `spam` sem certeza absoluta.
- Escreva respostas a clientes em português profissional, assinadas como "Equipe Isotton".
- As ações aparecem no FreeScout como o usuário "Agente IA".

## Endpoints

| Método | Rota | Descrição |
|---|---|---|
| GET | `/mailboxes` | Lista mailboxes |
| GET | `/conversations` | Filtros: `mailbox_id`, `status` (active\|pending\|closed\|spam), `assignee_id`, `customer_id`, `q`, `page`, `per_page` (máx 100) |
| GET | `/conversations/{id}` | Conversa completa + threads |
| POST | `/conversations` | `{mailbox_id, subject, body(HTML), customer_email, customer_name?, assignee_id?, status?}` — envia e-mail |
| POST | `/conversations/{id}/reply` | `{body(HTML), status?, cc?, bcc?}` — envia e-mail; sem `status` o core marca `pending` |
| POST | `/conversations/{id}/note` | `{body}` — nota interna, sem e-mail |
| PATCH | `/conversations/{id}` | `{status?}` e/ou `{assignee_id?}` (`null` desatribui) |
| GET | `/customers` | `?q=` (nome/email/empresa) ou `?email=` exato |
| POST | `/customers` | `{email, first_name?, last_name?, company?}` — upsert por e-mail |
| PUT | `/customers/{id}` | `{first_name?, last_name?, company?}` |
| GET | `/customers/{id}/conversations` | Histórico do cliente |

Respostas: `{data: …}` (listas incluem `meta` com paginação). Erros: `401` chave inválida, `404` não encontrado, `422` validação (`{errors: {...}}` ou `{error: "..."}`).

## Fluxo típico de suporte

1. `GET /conversations?status=active&mailbox_id=2` — ver fila (mailbox 2 = Suporte Isotton)
2. `GET /conversations/{id}` — ler a thread completa
3. Contexto do cliente: `GET /customers/{id}/conversations`
4. Responder: `POST /conversations/{id}/reply` (revisar o texto antes!)
5. Fechar: `PATCH /conversations/{id}` com `{"status": "closed"}`

Código-fonte do módulo: https://github.com/anisotton/freescout-agent-api
