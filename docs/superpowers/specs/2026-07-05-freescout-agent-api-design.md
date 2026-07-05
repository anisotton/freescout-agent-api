# FreeScout Agent API + Skill Paperclip — Design

**Data:** 2026-07-05
**Repo:** https://github.com/anisotton/freescout-agent-api
**Status:** Aprovado por Anderson (brainstorming em 2026-07-05)

## Contexto

A Isotton Corp roda um FreeScout em produção:

- **URL:** https://support.isotton.com.br
- **Infra:** Coolify (serviço `Isotton - Freescout`, uuid `v11sns1lgwqcmbsndstiutbc`) no servidor Contabo (`38.242.232.132`)
- **Imagem:** `nfrastack/freescout:latest` + MariaDB, volume `freescout-data:/data`
- **Estado atual:** nenhum módulo de API instalado — `/api/conversations` e `/api/mailboxes` retornam 404

Os agentes do Paperclip (Isotton Corp, company `c282c1b4-cc48-404d-a349-b89e776b79b8`, dashboard no servidor Lyra) precisam acessar o FreeScout para operar suporte: ler conversas, responder clientes, criar/gerenciar tickets e gerenciar clientes.

**Decisão:** desenvolver módulo próprio (não comprar o módulo oficial "API & Webhooks", não forkar o core). O FreeScout é Laravel (base 5.5) com sistema de módulos (nwidart/laravel-modules); um módulo drop-in sobrevive a updates do core e não exige build de imagem própria.

## Entregáveis

1. **Módulo `AgentApi`** — módulo Laravel no repo `anisotton/freescout-agent-api`
2. **Deploy** — módulo instalado no container em produção via volume `/data`
3. **Skill `freescout`** — company skill no Paperclip (instalada, sem atribuição a agentes)

## Parte 1 — Módulo `AgentApi`

### Autenticação

- Header `X-Agent-Api-Key` comparado com a env var `AGENT_API_KEY` (definida no Coolify)
- Requisição sem chave ou com chave errada → `401` JSON
- Escritas (reply, note, criação) são atribuídas a um usuário FreeScout dedicado ("Agente IA"), configurável via env var `AGENT_API_USER_ID`

### Endpoints (JSON, prefixo `/api/agent`)

| Método | Rota | Função |
|---|---|---|
| GET | `/api/agent/mailboxes` | Listar mailboxes |
| GET | `/api/agent/conversations` | Listar/filtrar: `mailbox_id`, `status`, `customer_id`, `q` (busca), paginação |
| GET | `/api/agent/conversations/{id}` | Conversa completa com threads |
| POST | `/api/agent/conversations` | Criar conversa (dispara e-mail ao cliente) |
| POST | `/api/agent/conversations/{id}/reply` | Responder cliente (dispara e-mail) |
| POST | `/api/agent/conversations/{id}/note` | Nota interna (não envia e-mail) |
| PATCH | `/api/agent/conversations/{id}` | Alterar `status` / `assignee` |
| GET | `/api/agent/customers` | Buscar clientes (`q`, `email`, paginação) |
| POST | `/api/agent/customers` | Criar cliente |
| PUT | `/api/agent/customers/{id}` | Atualizar cliente |
| GET | `/api/agent/customers/{id}/conversations` | Histórico de conversas do cliente |

### Implementação

- Usa os models e helpers internos do FreeScout (`Conversation`, `Thread`, `Customer`, eventos) para que replies/criações disparem os mesmos e-mails, eventos e workflows da UI — **nunca** escrever direto no banco por SQL
- Erros de validação → `422` JSON com mensagens por campo
- Respostas seguem formato JSON consistente (`data` + paginação onde aplicável)

## Parte 2 — Deploy

1. Verificar no container como a imagem `nfrastack/freescout` monta a pasta `Modules/` sobre o volume `/data` (caminho exato é detalhe de implementação a confirmar no servidor)
2. Clonar/copiar o módulo para a pasta de módulos persistida
3. Ativar o módulo (`php artisan module:...` / UI de módulos) e ajustar permissões
4. Adicionar `AGENT_API_KEY` (gerada aleatoriamente) e `AGENT_API_USER_ID` nas envs do serviço no Coolify
5. Criar o usuário FreeScout "Agente IA"
6. O repo terá `README.md` com passo a passo e script de deploy/update (re-clone + re-ativação)

## Parte 3 — Skill `freescout` no Paperclip

- `SKILL.md` no padrão das demais skills locais do Lyra (fonte `local_path`)
- Conteúdo: base URL, header de auth + chave, referência dos endpoints com exemplos `curl`, e guardrails:
  - "Reply e criação de conversa enviam e-mail real ao cliente — revise o conteúdo antes de enviar"
  - "Use nota interna para registrar raciocínio, não reply"
- Instalada via API de company skills do Paperclip na Isotton Corp, **sem atribuição a agentes** (Anderson atribui depois)

## Validação

Smoke test via `curl` contra produção após deploy:

1. `GET /mailboxes` → 200 com lista
2. Requisição sem chave → 401
3. Criar conversa de teste em mailbox de teste → e-mail chega
4. Reply na conversa de teste → e-mail chega
5. Nota interna → aparece na UI, sem e-mail
6. PATCH status/assignee → refletido na UI
7. CRUD de cliente + histórico → 200

## Riscos

- **Updates do FreeScout podem quebrar o módulo** (API interna não é estável). Mitigação: módulo pequeno, superfície mínima, smoke test após updates da imagem
- **Reply via API envia e-mail real** — guardrails na skill; testes só em mailbox/conversa de teste
- **Chave única compartilhada** — aceito por ora (padrão já usado nas skills internas); rotação simples via env no Coolify
