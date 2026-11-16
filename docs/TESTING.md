# Testes

## Como rodar

```sh
podman compose up -d postgres redis
./vendor/bin/pest
```

- PostgreSQL e Redis **reais** (banco `ane_test`; Redis bancos 14 e 15, limpos a cada teste). Nada de SQLite nem cache em memória.
- Jobs são capturados (`Queue::fake`) e executados explicitamente pelos testes, para controlar o relógio (debounce) e a ordem.
- O único dublê é o `Tests\Support\ScriptedTurnHandler` (roteiro de respostas do turno), que existe só em `tests/`. A partir da Fase 4 entra o `FakeLlmProvider`.
- Callbacks: o destino HTTP é simulado com `Http::fake` (é o sistema do chamador, externo ao núcleo).
- Na imagem PHP 8.4: `podman compose run --rm --no-deps -T -e DB_HOST=postgres -e DB_PORT=5432 -e REDIS_HOST=redis -e REDIS_PORT=6379 app ./vendor/bin/pest`

## Cobertura dos cenários do prompt (§16) — situação após a Fase 1

| # | Cenário | Situação | Onde |
|---|---|---|---|
| 1 | Cliente que responde normalmente | Parcial: turno confirma resposta, histórico e outbox. Fluxo na Fase 3 | `Feature/Turn/TurnLifecycleTest` |
| 2 | Perguntas entre etapas | Fase 3 | — |
| 3 | Mudança de assunto | Fase 3/4 | — |
| 4 | Várias mensagens seguidas (debounce, resposta única) | **Coberto** | `TurnLifecycleTest`: agrupa mensagens…, não executa antes do prazo… |
| 5 | Mensagem nova durante o processamento (`superseded`) | **Coberto** | `TurnLifecycleTest`: marca o turno como superseded…, max_supersede |
| 6 | Dado informado antes de ser pedido | Fase 2/3 | — |
| 7 | Correção de dado confirmado | Fase 2 | — |
| 8 | Baixa confiança | Fase 3/4 | — |
| 9 | Cliente volta após horas/dias | Parcial: `tempo_inativo_s` exposto. Fluxo na Fase 3 | `ConversationApiTest` |
| 10 | Mais de 30 interações | Fase 2 | — |
| 11 | Reinício do worker durante um turno | **Coberto** (idempotência + sweeper de turno preso) | `TurnLifecycleTest` (idempotente), `SweepersTest` |
| 12 | Falha do modelo, falha do Redis, duplicada, concorrência | **Coberto** para a fundação: falha com backoff e handoff, Redis fora (lock no Postgres, ingestão 202), duplicada (idempotência e 409), lock por conversa | `TurnLifecycleTest`, `MessageIngestionTest` |
| 13 | Isolamento entre tenants e conversas | **Coberto** (API, escopo global, FK composta, tenant_id imutável) | `Feature/TenantIsolationTest` |
| 14 | Validador de saída; callback com retentativas | Callback **coberto** (HMAC, backoff, dead-letter, ordem, sem redirect). Validador na Fase 4 | `Feature/Delivery/CallbackDeliveryTest` |
| 15 | Handoff e retomada | **Coberto** | `ConversationApiTest`, `TurnLifecycleTest` |

Mídia: Fase 5.

## Limitação conhecida

A concorrência real entre processos (duas requisições simultâneas com o mesmo `message_id`) é garantida por restrições do banco (único `(tenant_id, external_message_id)`, `INSERT … ON CONFLICT` da conversa, `FOR UPDATE`), e o caminho de recuperação existe no código, mas ainda não há um teste com processos paralelos. Entra na suíte `Concurrency` (Fase 2), com `DatabaseMigrations` e processos separados.
