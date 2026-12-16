# Núcleo de IA da Ane — Arquitetura (Fase 0)

> Status: documento histórico da Fase 0. **O motor de fluxo YAML, o interpretador, o Responder e o handoff humano descritos aqui foram substituídos pela plataforma de agentes** (fase D): veja [`AGENTES.md`](AGENTES.md). Ingestão, turnos, outbox, memória, mídia e conhecimento continuam valendo.
> Documentos irmãos: [`RESPOSTAS_E_ANALISES.md`](RESPOSTAS_E_ANALISES.md) (detalhe da geração de respostas e das etapas da análise de mídia, **foco atual**), [`DECISIONS.md`](DECISIONS.md) (decisões e perguntas em aberto) e [`openapi.yaml`](openapi.yaml) (contrato da API).
> Referência: `ane-nucleo-ia-prompt-v2.md` (as seções citadas como §N são desse documento).

## Sumário

1. Visão geral e princípios
2. Stack e versões
3. Componentes e responsabilidades
4. Ciclo de vida de um turno (debounce, lock, superseded, outbox)
5. Banco de dados: tabelas e relacionamentos
6. Filas, Redis e tarefas agendadas
7. Contrato da API (resumo)
8. Formato do fluxo
9. Motor de fluxo: semântica de execução
10. Memória estruturada
11. Pipeline de mídia
12. Camada LLM
13. Conhecimento e ferramentas
14. Validador de saída
15. Handoff, custos e observabilidade
16. Segurança, multi-tenant e LGPD
17. Painel administrativo
18. Estratégia de testes
19. Migração do n8n
20. Estrutura de pastas
21. Riscos

---

## 1. Visão geral e princípios

O núcleo é um serviço HTTP **sem canal próprio**: um sistema chamador (hoje o n8n, depois o integrador de WhatsApp) envia mensagens e anexos, e o núcleo devolve o conteúdo das respostas por callback assinado.

Cinco princípios guiam todas as decisões abaixo:

| # | Princípio | Consequência prática |
|---|---|---|
| P1 | **O LLM interpreta e redige; o backend decide.** | O LLM produz um JSON de interpretação e textos; quem muda etapa, grava dado e escolhe a mensagem é o motor de fluxo. A transição sugerida pelo LLM é só uma dica. |
| P2 | **PostgreSQL é a fonte da verdade.** | Redis guarda apenas fila, lock, debounce e cache. A correção do sistema não depende do Redis: tudo que o Redis faz pode ser refeito a partir do banco. |
| P3 | **Fluxo, parâmetros, textos e prompts são dados.** | Ficam versionados no banco e são editáveis no painel; o código só conhece o *contrato* do fluxo. |
| P4 | **Um turno é atômico.** | Estado, resposta e outbox são gravados numa única transação no fim do turno. Antes disso nada é visível. |
| P5 | **Tudo é auditável e custeado.** | Cada chamada ao modelo, ferramenta, análise de mídia e mudança de estado vira registro com custo, versão e origem. |

```
                       ┌────────────────────────── Núcleo Ane ───────────────────────────┐
 Sistema chamador      │                                                                 │
 (n8n / integrador) ──►│ API v1 ─► Ingestão ─► [PG: messages, turns] ─► fila "turns"      │
        ▲              │                │                                    │           │
        │              │                └─► fila "media" ─► MediaPipeline ───┤           │
        │              │                                                     ▼           │
        │              │                     TurnOrchestrator: contexto → Interpretador │
        │              │                     → FlowEngine → Responder → OutputValidator  │
        │              │                     → commit (estado + deliveries)             │
        │              │                                                     │           │
        └── callback ◄─│──────────── fila "deliveries" ◄── DeliveryDispatcher┘           │
            HMAC       │                                                                 │
                       │  Painel Filament · Horizon · Scheduler · OpenAI · disco · pgvector│
                       └─────────────────────────────────────────────────────────────────┘
```

---

## 2. Stack e versões

Versões estáveis verificadas no Packagist em 16/11/2026. A versão exata é fixada no `composer.lock` na Fase 1.

| Item | Versão proposta | Observação |
|---|---|---|
| PHP | 8.4 no container (8.3+ exigido) | A máquina local tem 8.5; o container fixa 8.4 até todas as dependências declararem suporte a 8.5. Confirmar na Fase 1. |
| Laravel | 13.x (13.42 atual) | |
| Filament | 5.x (5.11 atual) | Compatibilidade com Laravel 13 confirmada no `composer require` da Fase 1. |
| Horizon | 5.x (5.51 atual) | |
| Pest | 4.x | A 5.x exige PHPUnit 13; o Laravel 13 ainda fixa o 12 (D-27). |
| Larastan | 3.x, nível 8 | Pint com o preset `laravel`. |
| PostgreSQL | 17 + `pgvector` | PostgreSQL próprio (D-04). Imagem `pgvector/pgvector:pg17` no desenvolvimento. |
| Redis | 7.x | |
| Outros | `pgvector/pgvector` (PHP), `giggsey/libphonenumber-for-php`, `symfony/expression-language`, `opis/json-schema`, `spatie/laravel-data` | |
| Container | `poppler-utils`, `qpdf`, Imagick com `libheif`, `exiftool` (somente para teste) | |
| Dev | Podman Compose (a máquina tem Podman 5.8; o mesmo `compose.yaml` roda em Docker) | |

---

## 3. Componentes e responsabilidades

Organizados por domínio em `app/Domain/*`. Cada domínio expõe serviços e DTOs; os `Jobs` e `Controllers` são finos e só orquestram.

| Domínio | Componente | Responsabilidade |
|---|---|---|
| **Tenancy** | `TenantContext`, trait `BelongsToTenant` | Resolver o tenant pela chave de API (HTTP) ou pelo payload do job; aplicar *global scope*; falhar se não houver tenant definido. |
| **Conversation** | `MessageIngestor` | Validar, deduplicar (idempotência), atribuir `seq`, persistir mensagem e anexos, abrir/atualizar o turno pendente, disparar mídia e debounce. |
| | `TurnScheduler` | Debounce: calcula o prazo do turno e agenda `ProcessTurnJob`. |
| | `ConversationLock` | Lock por conversa: Redis (preferencial) com contingência `pg_advisory_xact_lock`. |
| | `TurnOrchestrator` | Executa os passos 3–9 do pipeline (§4). Único ponto que chama Flow, Llm e Memory em sequência. |
| | `ConversationKey`, `PhoneNormalizer` | Validação do formato da chave e normalização E.164. |
| **Memory** | `HistoryLoader` | Últimas N interações do PostgreSQL (cache Redis opcional, invalidado no commit). |
| | `StateRepository` | Lê/grava `conversation_state` com *optimistic locking* (`version`). |
| | `StateMutator` | Aplica as regras de fonte/confiança (§10) e gera `StateMutation[]` + `state_events`. Não grava nada sozinho. |
| **Flow** | `FlowLoader`, `FlowValidator` | Carrega a versão do fluxo da conversa, valida contra o JSON Schema e compila as expressões. |
| | `FlowEngine` | Função quase pura: `(FlowVersion, State, TurnInput) → TurnDecision`. |
| | `ConditionEvaluator` | Symfony ExpressionLanguage em modo restrito (variáveis e funções em lista branca). |
| | `CalculatorRegistry` | Classes `Calculator` registradas por nome. |
| | `ParameterResolver` | Resolve `flow_parameters` (tenant → fluxo → padrão) e devolve um *snapshot* imutável por turno. |
| **Llm** | `LlmProvider` (interface), `OpenAiProvider`, `FakeLlmProvider` | Chamada ao modelo, saída estruturada, visão, cache de prompt e capacidades por modelo. |
| | `ModelRouter`, `CircuitBreaker` | Slot → modelo, contingência e disjuntor. |
| | `PromptBuilder` | Monta o prompt em camadas pensando em cache (§12.3). |
| | `Interpreter`, `Responder` | Chamadas de interpretação e de redação. |
| | `CostMeter` | Calcula o custo a partir de `model_prices` e grava `llm_calls`. |
| **Media** | `AttachmentFetcher` | Download seguro (SSRF, tamanho, timeout) ou recebimento multipart. |
| | `MediaPipeline` | Pré-processamento → classificação → extração → validação → qualidade → persistência. |
| | `MediaProcessor` (interface) | `ImageProcessor`, `PdfProcessor`; `AudioProcessor` fica previsto e não implementado. |
| | `DocumentValidators` | CPF/CNPJ, datas, coerência entre campos. |
| | `NameMatcher` | Conferência de nomes (§11.6). |
| **Knowledge** | `KnowledgeIndexer`, `KnowledgeRetriever` | Chunking, embeddings e busca top-k com limiar no pgvector. |
| | `ToolRegistry` | Ferramentas com nome, schema, handler, limite por turno e cache. |
| **Delivery** | `OutboxWriter` | Cria `deliveries` dentro da transação do turno. |
| | `DeliveryDispatcher` | Envia o callback (HMAC), faz retentativas, dead-letter e mantém a ordem por conversa. |
| | `OutputValidator` | Regras configuráveis de saída (§14). |
| **Observability** | `TurnTelemetry`, `PiiMasker` | Logs JSON com `correlation_id`, mascaramento de dados pessoais e métricas. |

---

## 4. Ciclo de vida de um turno

Um **turno** é uma execução do pipeline que consome um intervalo contíguo de mensagens de entrada (`input_from_seq..input_to_seq`) e produz no máximo uma entrega. O turno é uma entidade própria (tabela `turns`), o que permite reprocessar, auditar e medir custo por turno.

### 4.1 Ingestão (síncrona, dentro do request)

```
POST /api/v1/messages
 1. Autentica a chave → tenant + api_client; rate limit por chave.
 2. Valida o payload e o formato de conversation_key.
 3. Calcula payload_hash = sha256(JSON canônico do payload, sem campos voláteis).
 4. BEGIN
      INSERT messages (...) ON CONFLICT (tenant_id, external_message_id) DO NOTHING
      ├─ conflito e mesmo hash   → devolve o recurso existente (200, mesmo id). Fim.
      └─ conflito e hash diferente → 409 idempotency_conflict. Fim.
      UPSERT conversations; UPDATE conversations SET last_seq = last_seq + 1 RETURNING last_seq  → seq
      INSERT message_attachments (status = pending)
      UPSERT turn pendente da conversa (status = collecting), estende input_to_seq
    COMMIT
 5. Após o commit: despacha FetchAndAnalyzeAttachmentJob (fila media) por anexo
    e chama TurnScheduler::touch(conversation).
 6. Responde 202 { id, status: "queued", conversation_key, seq }.
```

- O `seq` vem de um contador **na linha da conversa** (incremento atômico), não do `timestamp` informado (§5).
- Se o Redis estiver fora no passo 5, o request **ainda responde 202**: a mensagem e o turno pendente já estão no PostgreSQL, e o `TurnSweeper` (a cada minuto) despacha os turnos órfãos assim que a fila volta.
- Conversa com status `humano`: a mensagem é registrada no histórico, mas nenhum turno é aberto.

### 4.2 Debounce

```
deadline = min(última_mensagem_em + janela (4 s), primeira_mensagem_do_turno_em + espera_máxima (15 s))
```

- `TurnScheduler::touch` grava `turns.debounce_deadline` (PostgreSQL) e despacha `ProcessTurnJob` com `delay` até esse prazo. Despachos repetidos são inofensivos: o job compara o prazo atual do turno e, se ele foi estendido, se reagenda (`release`) até o novo prazo.
- O job só começa a processar quando `now >= deadline` **e** todas as análises de mídia do intervalo terminaram ou estouraram o tempo (`media.max_wait_seconds`). Se a mídia estiver demorando e o parâmetro `media.aviso_analisando_apos_s` estiver ligado, o motor gera uma entrega intermediária com o template `aviso_analisando` (uma vez por turno).

### 4.3 Lock e processamento

```
ProcessTurnJob(turn_id)
 1. Adquire o lock da conversa: Redis lock (dono = turn_id, TTL 180 s).
    Se o Redis falhar, usa advisory lock de SESSÃO do Postgres (pg_try_advisory_lock), liberado no fim do turno (D-29).
    Lock ocupado → release com atraso curto (no máximo um turno ativo por conversa).
 2. Marca o turno como processing e congela input_to_seq.
 3. Carrega o contexto: histórico (N interações) + estado (com version) + etapa + versão do fluxo + snapshot de parâmetros.
 4. Monta o TurnInput: mensagens do intervalo + eventos de mídia + eventos do sistema (tempo_inativo, divergencia).
 5. Interpretador (LLM, JSON Schema) → Interpretation validada.
 6. FlowEngine → TurnDecision { mutations[], plano_de_mensagens[], actions[], eventos[] }.
 7. Responder: template exato renderizado sem LLM; texto adaptável ou livre (dúvida + RAG) via LLM.
 8. OutputValidator → aprova, regenera uma vez, usa template de contingência ou faz handoff.
 9. COMMIT ATÔMICO (abaixo).
```

Os passos 3 a 8 **não escrevem estado nenhum**. Gravam apenas registros de telemetria (`llm_calls`, `tool_calls`), que servem para custo mesmo quando o turno é descartado.

### 4.4 Commit atômico, `superseded` e outbox

```sql
BEGIN;
  SELECT last_seq, status FROM conversations WHERE id = :conv FOR UPDATE;
  -- (a) chegou mensagem nova do cliente durante o turno? (existe turno aberto "collecting" na conversa)
  IF existe turno aberto THEN
       UPDATE turns SET status = 'superseded', superseded_by = <aberto>;
       mensagens deste turno passam para o turno aberto (input_from_seq recua); COMMIT;
       → o turno aberto segue o próprio debounce (o cliente ainda está digitando)
       → FIM (nenhuma resposta é entregue)
  -- (b) a conversa foi para humano durante o turno?
  IF status = 'humano' THEN turn → 'discarded'; COMMIT; FIM
  UPDATE conversation_state SET ..., version = version + 1 WHERE id = :s AND version = :v_lida;   -- optimistic lock
  INSERT state_events (...);
  INSERT messages (direction = outbound, role = assistant, turn_id, ...);   -- respostas da Ane no histórico
  INSERT deliveries (status = pending | shadow_suppressed, payload, delivery_seq);
  INSERT human_handoffs (se houver ação handoff); UPDATE conversations SET status = ...
  UPDATE turns SET status = 'committed', totais de custo;
COMMIT;
→ após o commit: despacha DeliverJob(delivery_id)
```

- O `FOR UPDATE` na linha da conversa serializa o commit com a ingestão (que também trava essa linha para incrementar `last_seq` e abrir o turno). Isso garante a regra `superseded` **mesmo sem Redis**. O lock Redis serve apenas para não desperdiçar chamadas ao modelo processando a mesma conversa em paralelo.
- O turno substituído não entrega nada. Os custos dele ficam registrados e somados à conversa.
- Para evitar laço infinito com um cliente que digita sem parar, existe `turno.max_supersede` (padrão 3). Depois disso, o turno é confirmado mesmo com mensagens novas, que ficam para o próximo turno.

### 4.5 Falhas e retomada

| Situação | Comportamento |
|---|---|
| LLM falha (timeout, 5xx, JSON inválido após 1 reparo) | O turno **não** confirma nada; volta para a fila com backoff (`10 s, 30 s, 90 s`). Após `turno.max_falhas` (padrão 3), o turno é confirmado só com a ação `handoff` (motivo `falha_modelo`) e o template `contingencia_falha`, se existir. |
| Worker morre no meio do turno | Nada foi confirmado. O lock Redis expira pelo TTL e o job volta à fila (`retry_after`). O turno é reexecutado do passo 1: a retomada é idempotente porque todo efeito está no commit. |
| Job executado duas vezes | O `turn.status` é verificado sob lock: um turno `committed` ou `superseded` vira no-op. |
| Redis indisponível | A ingestão continua (202). Os locks caem no advisory lock do Postgres. As filas param, e o `TurnSweeper` e o `DeliverySweeper` (cron) redespacham quando o Redis volta. |
| Falha no callback | A entrega é independente do turno: retentativas com backoff exponencial e depois dead-letter (§6). |

---

## 5. Banco de dados

Convenções: chaves `uuid` (v7, ordenáveis por tempo); `tenant_id` em **todas** as tabelas de domínio, com **FK composta** `(tenant_id, x_id)` nas relações, o que torna impossível no nível do banco uma linha de um tenant apontar para outra de outro tenant; `jsonb` para estruturas; `created_at`/`updated_at`; dados pessoais com *encrypted casts* (marcados com 🔒).

### 5.1 Diagrama (principais relações)

```
tenants 1─┬─n api_clients
          ├─n conversations 1─┬─1 conversation_state 1─n state_events
          │                   ├─n messages 1─n message_attachments 1─n media_analyses
          │                   ├─n turns 1─┬─n llm_calls
          │                   │           ├─n tool_calls
          │                   │           └─n deliveries 1─n delivery_attempts
          │                   └─n human_handoffs
          ├─n flow_definitions 1─n flow_versions ◄── conversations.flow_version_id
          ├─n flow_parameters, message_templates, prompt_versions, output_rules
          └─n knowledge_documents 1─n knowledge_document_versions 1─n knowledge_chunks (vector)
model_prices (global) · users / roles / audit_logs (painel)
```

### 5.2 Tabelas

| Tabela | Colunas principais | Índices e restrições |
|---|---|---|
| `tenants` | `id`, `slug`, `name`, `settings jsonb` (identidade da IA, idioma, limites), `status` | `slug` único |
| `api_clients` | `id`, `tenant_id`, `name`, `key_prefix`, `key_hash` (SHA-256 + pepper), `callback_url`, `callback_secrets` 🔒 (lista, permite rotação), `scopes`, `rate_limit_per_min`, `revoked_at`, `last_used_at` | `key_prefix` único |
| `conversations` | `id`, `tenant_id`, `conversation_key`, `status` (`em_andamento`, `aguardando_cliente`, `humano`, `encerrada`, `erro`), `flow_version_id`, `last_seq`, `last_delivery_seq`, `last_inbound_at`, `last_outbound_at`, `cost_total_micros`, `shadow` | único `(tenant_id, conversation_key)` |
| `messages` | `id`, `tenant_id`, `conversation_id`, `turn_id`, `seq`, `direction` (`in`, `out`), `role` (`cliente`, `ane`, `atendente`, `sistema`), `content` 🔒, `external_message_id`, `payload_hash`, `sent_at` (informado), `received_at`, `caller_context jsonb`, `status` | único `(tenant_id, external_message_id)` quando não nulo; `(conversation_id, seq)` |
| `message_attachments` | `id`, `tenant_id`, `message_id`, `external_id`, `kind`, `declared_mime`, `detected_mime`, `filename`, `size`, `sha256`, `storage_path`, `source_url_host`, `status` (`pending`, `downloaded`, `analyzed`, `rejected`, `purged`), `problem`, `purge_after` | `(conversation_id, sha256)` para deduplicação |
| `extraction_schemas` | `id`, `tenant_id` (nulo = núcleo), `document_type`, `version`, `schema jsonb`, `status` | único `(tenant_id, document_type, version)` |
| `media_analyses` | `id`, `tenant_id`, `attachment_id`, `page`, `pipeline_version`, `stages jsonb`, `classification`, `classification_confidence`, `document_subtype` (CNH/RG/CIN…), `side`, `fields` 🔒 (`{campo: {valor, confianca, legivel, fonte}}`), `validations jsonb`, `quality jsonb`, `problems text[]`, `text_layer_used`, `passes`, `model`, `cost_micros`, `duration_ms`, `reused_from_id` | por anexo |
| `turns` | `id`, `tenant_id`, `conversation_id`, `status` (`collecting`, `waiting_media`, `processing`, `committed`, `superseded`, `discarded`, `failed`), `input_from_seq`, `input_to_seq`, `debounce_deadline`, `first_message_at`, `attempts`, `flow_version_id`, `parameters_snapshot jsonb`, `interpretation jsonb`, `decision jsonb`, `error`, `cost_micros`, `latency_ms`, `dry_run` | `(conversation_id, status)`; no máximo um `collecting` por conversa (índice único parcial) |
| `conversation_state` | `id`, `tenant_id`, `conversation_id`, `core jsonb` 🔒 (cliente, contato, documentos, etapa, status, última pergunta, aguardando_resposta, tentativas), `dados jsonb` 🔒 (schema do fluxo), `version` | único `conversation_id` |
| `state_events` | `id`, `tenant_id`, `conversation_id`, `turn_id`, `path`, `before` 🔒, `after` 🔒, `origin` (`interpretacao`, `documento`, `motor`, `painel`, `importacao`), `reason`, `actor_user_id` | `(conversation_id, created_at)`. Somente inserção. |
| `flow_definitions` | `id`, `tenant_id`, `name`, `published_version_id` | único `(tenant_id, name)` |
| `flow_versions` | `id`, `tenant_id`, `flow_definition_id`, `number`, `source_yaml`, `compiled jsonb`, `schema_version`, `checksum`, `status` (`draft`, `published`, `archived`), `published_at`, `published_by`, `migration_map jsonb` | único `(flow_definition_id, number)` |
| `flow_parameters` | `id`, `tenant_id`, `flow_definition_id` (nulo = tenant inteiro), `key`, `value jsonb`, `type`, `description`, `updated_by` | único `(tenant_id, flow_definition_id, key)`; histórico em `audit_logs` |
| `message_templates` | `id`, `tenant_id`, `flow_definition_id`, `key`, `mode` (`exato`, `adaptavel`), `body`, `variables`, `version`, `active` | único `(tenant_id, flow_definition_id, key, version)` |
| `prompt_versions` | `id`, `tenant_id` (nulo = núcleo), `key` (`interpreter.system`, `responder.system`, `media.extract.fatura`…), `version`, `content`, `sha256`, `status` | único `(tenant_id, key, version)` |
| `output_rules` | `id`, `tenant_id`, `type` (`termo_proibido`, `regex`, `max_mensagens`…), `config jsonb`, `active` | |
| `knowledge_documents` / `_versions` | documento, categoria (`faq`, `playbook:objecoes`…), versão, `status` (`draft`, `approved`, `retired`), `approved_by` | |
| `knowledge_chunks` | `id`, `tenant_id`, `document_version_id`, `content`, `embedding vector(D)`, `metadata jsonb` | índice HNSW (`vector_cosine_ops`) + filtro por tenant |
| `llm_calls` | `id`, `tenant_id`, `conversation_id`, `turn_id`, `media_analysis_id`, `slot`, `model`, `prompt_version_ids`, `input_tokens`, `cached_tokens`, `output_tokens`, `reasoning_tokens`, `cost_micros`, `latency_ms`, `attempt`, `status`, `error`, `request_id_provider` | `(tenant_id, created_at)` |
| `tool_calls` | `id`, `tenant_id`, `turn_id`, `tool`, `input jsonb`, `output jsonb`, `cache_hit`, `latency_ms`, `error` | |
| `deliveries` | `id` (= `delivery_id`), `tenant_id`, `conversation_id`, `turn_id`, `delivery_seq`, `event`, `payload jsonb` 🔒, `status` (`pending`, `delivering`, `delivered`, `failed`, `dead`, `shadow_suppressed`, `superseded`), `attempts`, `next_attempt_at`, `last_error` | `(status, next_attempt_at)`; único `(conversation_id, delivery_seq)` |
| `delivery_attempts` | `delivery_id`, `http_status`, `latency_ms`, `error`, `response_excerpt` | |
| `human_handoffs` | `id`, `tenant_id`, `conversation_id`, `turn_id`, `reason`, `source` (`motor`, `api`, `painel`), `started_at`, `resumed_at`, `resumed_by` | |
| `model_prices` | `model`, `input_per_mtok`, `cached_input_per_mtok`, `output_per_mtok`, `image_policy`, `valid_from`, `valid_to` | |
| `audit_logs` | `actor`, `action` (`reveal_pii`, `edit_state`, `publish_flow`, `preview_file`, `redeliver`…), `subject`, `before`, `after`, `reason`, `ip` | somente inserção |
| `users`, `roles` | painel: `admin`, `operador`, `leitura`; permissão `pii.reveal` à parte | |

Valores monetários ficam em **micro-unidades de USD** (`bigint`), para não haver erro de ponto flutuante. A conversão para BRL é feita só na exibição, com taxa configurável.

---

## 6. Filas, Redis e tarefas agendadas

### 6.1 Filas (Horizon)

| Fila | Jobs | Concorrência inicial | Timeout | Observação |
|---|---|---|---|---|
| `turns` | `ProcessTurnJob` | 10 | 120 s | Lock por conversa; é a fila sensível a latência. |
| `media` | `FetchAndAnalyzeAttachmentJob` | 4 (limitada, §8.8) | 180 s | Download, conversão e visão. Isolada para não travar os turnos. |
| `deliveries` | `DeliverJob` | 10 | 20 s | `WithoutOverlapping` por conversa, para manter a ordem de entrega. |
| `knowledge` | `IndexKnowledgeVersionJob` | 2 | 600 s | Embeddings em lote. |
| `maintenance` | retenção, expurgo LGPD, relatórios do modo sombra | 1 | longo | |

### 6.2 Uso do Redis (nada aqui é fonte da verdade)

| Chave | Uso | Se o Redis for perdido |
|---|---|---|
| `queues:*` | Filas do Horizon | O sweeper redespacha a partir de `turns` e `deliveries`. |
| `lock:conv:{id}` | Lock do turno | Advisory lock do Postgres; o commit é protegido pelo `FOR UPDATE`. |
| `hist:{conv}` | Cache do histórico (TTL 1 h, invalidado no commit) | Leitura do PG. |
| `cb:llm:{model}` | Disjuntor (contadores em janela) | O disjuntor recomeça fechado. |
| `rl:{api_client}` | Rate limit | Rate limit relaxado temporariamente. |
| `tool:{tool}:{hash}:{kb_version}` | Cache de ferramentas e RAG | Recalculado. |
| `wait:{message_id}` | Pub/sub para o long-poll do `GET ?wait=` | O GET passa a consultar o PG por polling. |

### 6.3 Scheduler

- `TurnSweeper` (1 min): turnos `collecting` com prazo vencido e sem job, ou `processing` com lock expirado.
- `DeliverySweeper` (1 min): `pending` sem job e `failed` com `next_attempt_at` vencido.
- `RetentionPurge` (diário): arquivos com `purge_after` vencido; ficam apenas os campos extraídos.
- `InactivityTick` (configurável, desligado por padrão): emite o evento `inatividade` para fluxos que tenham etapas com prazo. Não envia mensagem por conta própria; quem decide é o fluxo.

### 6.4 Entrega de callbacks

- Cabeçalhos: `Ane-Signature: t=<unix>,v1=<hex HMAC-SHA256(secret, t + "." + body)>` (até dois `v1` durante rotação de segredo), `Ane-Delivery-Id`, `Ane-Event`, `Ane-Delivery-Seq`.
- O destinatário deve rejeitar assinaturas com mais de 5 min de diferença e deduplicar por `delivery_id`.
- Sucesso = qualquer `2xx`. Retentativas: 10 s, 30 s, 2 min, 10 min, 30 min, 1 h, 3 h (configurável) e depois `dead`. Reentrega manual pelo painel.
- **Ordem:** `delivery_seq` cresce por conversa. O dispatcher não envia `n+1` enquanto `n` estiver pendente ou em retentativa (com timeout configurável para não travar a conversa indefinidamente). O chamador também recebe o `seq` e pode ordenar.

---

## 7. Contrato da API (resumo)

O contrato completo está em [`openapi.yaml`](openapi.yaml) (OpenAPI 3.1, incluindo o webhook de callback).

| Método | Rota | Função |
|---|---|---|
| POST | `/api/v1/messages` | Recebe a mensagem (JSON ou multipart). `202` + recurso da mensagem. Reenvio idempotente devolve `200` com o mesmo recurso. |
| GET | `/api/v1/messages/{id}` | Status do processamento e resposta, se pronta. `?wait=1..25` faz long-poll (modo síncrono). |
| GET | `/api/v1/conversations/{key}` | Etapa, status, dados (mascarados por padrão) e versão do fluxo. |
| POST | `/api/v1/conversations/{key}/handoff` | Humano assume (o bot silencia). |
| POST | `/api/v1/conversations/{key}/resume` | Devolve a conversa ao bot. |
| GET | `/api/v1/phone-numbers/normalize` | Normalizador E.164 para os chamadores. |
| GET | `/api/health` | Healthcheck (PG, Redis, filas). Sem autenticação; não revela detalhes. |

Ajustes de design em relação à §5 do prompt (detalhados em `DECISIONS.md`):

1. **Modo síncrono no GET, não no POST.** Com debounce de 4 s, um POST síncrono ficaria preso no mínimo esse tempo e se confunde com a mensagem agrupada. O fluxo recomendado: `POST` → `202` → `GET /messages/{id}?wait=20`.
2. **Erros no formato `application/problem+json` (RFC 9457)** com `code` estável e `errors[]` com todas as falhas de validação de uma vez.
3. **`X-Request-Id`** em toda resposta e cabeçalhos `RateLimit-*`.
4. **`author`** na mensagem de entrada (`cliente` ou `atendente`), para que as mensagens do atendente humano entrem no histórico durante o handoff. Ver a pergunta Q5.
5. `conversation_key` vai na URL com *percent-encoding* (`conta1%3A%2B5584999990000`). O formato é validado: `^[a-z0-9_-]{1,64}:[A-Za-z0-9+._-]{1,128}$`.

---

## 8. Formato do fluxo

> Referência completa e atualizada: [`FLUXO.md`](FLUXO.md). O exemplo abaixo é o da Fase 0.

YAML (ou JSON equivalente), validado por um JSON Schema versionado (`schema_version`). Na publicação, o YAML é compilado: as expressões são analisadas, as referências entre etapas, templates, calculadoras e parâmetros são resolvidas, e o resultado vai para `flow_versions.compiled`. Um fluxo que não compila **não pode ser publicado**.

### 8.1 Estrutura

```yaml
schema_version: 1
fluxo: fixture_neutro            # nome do flow_definition
etapa_inicial: saudacao

dados_schema:                    # schema da área "dados" do estado (JSON Schema)
  type: object
  properties:
    nome_cliente: { type: string, x-pii: true }
    documento_recebido: { type: boolean }

documentos:                      # o que o fluxo exige da análise de mídia (§11)
  identidade:
    campos: [tipo, lado, nome, cpf, numero, validade]
    lados_obrigatorios: [frente, verso]

parametros:                      # declarados aqui e editados no painel (flow_parameters)
  interpretacao.confianca_minima: { tipo: number, padrao: 0.7 }
  nomes.limiar_provavelmente_igual: { tipo: number, padrao: 0.85 }

gatilhos_globais:                # avaliados antes das transições da etapa
  - quando: "interpretacao.classe == 'pedido_humano'"
    acao: { tipo: handoff, motivo: pedido_do_cliente }
  - quando: "interpretacao.sinais.frustracao and estado.tentativas_frustracao >= 2"
    acao: { tipo: handoff, motivo: frustracao }

problemas_midia:                 # mapeamento problema → comportamento (§11.7)
  padrao: { acao: pedir_reenvio, template: midia_{problema} }
  protegido_por_senha: { acao: pedir_reenvio, template: midia_pdf_senha }
  arquivo_corrompido: { acao: pedir_reenvio, max: 2, ao_estourar: handoff }

etapas:
  - id: saudacao
    titulo: Saudação
    mensagem: { modo: exato, template: saudacao }
    espera_resposta: false
    transicoes:
      - para: coleta_nome

  - id: coleta_nome
    titulo: Coleta do nome
    mensagem: { modo: adaptavel, template: pedir_nome }
    espera_resposta: true
    respostas_esperadas: [dado_fornecido, correcao]
    campos_esperados: [nome_cliente]
    max_tentativas: 3
    ao_estourar_tentativas: { tipo: handoff, motivo: tentativas_estouradas }
    transicoes:
      - para: envio_documento
        quando: "dados.nome_cliente.fonte == 'confirmado'"

  - id: envio_documento
    titulo: Envio do documento
    mensagem: { modo: exato, template: pedir_documento, variaveis: { nome: "dados.nome_cliente.valor" } }
    espera_resposta: true
    permite_solicitar_midia: [documento_identidade]
    aceita_midia_fora_de_etapa: true
    ao_concluir:
      - { tipo: set, campo: dados.documento_recebido, valor: true }
    transicoes:
      - para: encerramento
        quando: "midia.identidade.frente_recebida and midia.identidade.verso_recebido and midia.identidade.cpf_valido"
      - para: envio_documento
        quando: "midia.ultimo_evento.tipo == 'divergencia_nome'"
        mensagem: { modo: exato, template: nome_divergente }

  - id: encerramento
    titulo: Encerramento
    mensagem: { modo: exato, template: encerramento }
    ao_entrar:
      - { tipo: status, valor: encerrada }
```

### 8.2 Elementos

| Campo | Tipo | Semântica |
|---|---|---|
| `id`, `titulo` | string | Identificador estável (usado no mapeamento de migração entre versões). |
| `condicao_entrada` | expressão | Bloqueio: se for falsa, a transição para a etapa é recusada e o motor procura a próxima. |
| `mensagem` | `{modo, template, variaveis}` | `exato`: renderizado sem LLM. `adaptavel`: o LLM reescreve partindo do template, com as restrições da etapa. |
| `espera_resposta` | bool | `false` → o motor encadeia a próxima etapa no mesmo turno (limite `fluxo.max_encadeamento`, padrão 5). |
| `respostas_esperadas` | lista de classes | Classes que contam como resposta da etapa. Classe fora da lista vai para o tratamento global. |
| `campos_esperados` | lista | Orientam o interpretador e o `StateMutator`. |
| `transicoes[]` | `{para, quando, mensagem?}` | Avaliadas em ordem; vence a primeira verdadeira. |
| `bloqueios[]` | `{quando, template}` | Impedem a conclusão da etapa e respondem com o template. |
| `ao_entrar`, `ao_concluir` | ações | `set`, `status`, `handoff`, `calcular` (calculadora → campo), `emitir_evento`, `consultar_ferramenta`. |
| `permite_solicitar_midia` | lista de classes | O validador de saída barra pedido de documento em etapa que não está nesta lista. |
| `aceita_midia_fora_de_etapa` | bool | Se `false`, a mídia é analisada e guardada, mas não altera o estado. |
| `max_tentativas`, `ao_estourar_tentativas` | int, ação | Contador por etapa no `core.tentativas`. |
| `etapa_retorno` | id | Para onde voltar depois de uma dúvida ou desvio (padrão: a própria etapa). |

### 8.3 Variáveis disponíveis nas expressões

`interpretacao.*` (classe, confiança, campos, sinais) · `dados.<campo>.{valor,fonte,confianca}` · `estado.*` (etapa, tentativas, tempo_inativo em segundos, status) · `midia.*` (eventos do turno + registro acumulado: `identidade.frente_recebida`, `fatura.valida`…) · `param('chave')` · `calc('nome', args)` · funções em lista branca (`len`, `contains`, `days_between`, `now`). **Não há acesso a objetos PHP nem chamada de métodos arbitrários.**

Escolha da linguagem de condição: **Symfony ExpressionLanguage** em vez de JSON Logic, por ser legível no YAML editado no painel. A segurança vem de compilar com uma lista fechada de nomes (variáveis e funções) e recusar qualquer outro nome na publicação. Ver D-09.

---

## 9. Motor de fluxo: semântica de execução

```
FlowEngine::decide(flow, state, input, params) → TurnDecision

1. Eventos de mídia → MediaEvents (documento_recebido, problema, divergencia, tipo_inesperado).
2. Gatilhos globais (em ordem). Se algum disparar handoff → decisão final.
3. Classe da interpretação:
   a. confianca < param(interpretacao.confianca_minima) → plano = [esclarecimento]; a etapa não muda; FIM.
   b. duvida / objecao / fora_de_contexto → plano = [resposta livre apoiada em conhecimento]
      + reapresentação curta da pergunta pendente (se a etapa pedir); etapa = etapa_retorno.
      Dúvida NUNCA conta como resposta da etapa (§6: "dúvida não é autorização").
   c. correcao / dado_fornecido → StateMutator propõe mutações (§10); reavalia as regras dependentes.
   d. afirmativa / negativa / neutra → conta como resposta somente se estiver em respostas_esperadas.
4. Campos fornecidos antes de serem pedidos são gravados (fonte inferido ou confirmado, conforme o caso)
   e não são perguntados de novo quando a etapa deles chegar.
5. Bloqueios da etapa → se algum for verdadeiro, plano = [template do bloqueio]; FIM.
6. Transições em ordem; a primeira verdadeira vence.
   interpretacao.transicao_solicitada só é aceita se corresponder a uma transição permitida
   cuja condição seja verdadeira. Caso contrário é ignorada e registrada.
7. Na nova etapa: ao_concluir (antiga) → ao_entrar (nova) → mensagem; se espera_resposta = false, encadeia.
8. Sem transição válida e com resposta esperada → tentativas++ (estourou → ao_estourar_tentativas).
```

Propriedades garantidas e testadas:

- O motor é **determinístico** dado `(fluxo, estado, input, parâmetros)`. Por isso é possível reprocessar em dry-run e reproduzir conversas da migração.
- O motor nunca chama o LLM nem grava nada; ele devolve uma decisão.
- **Migração de versão:** uma conversa fica em `flow_version_id` até uma migração explícita (painel ou artisan) com `migration_map` (`etapa_antiga → etapa_nova`), validada antes de aplicar.

---

## 10. Memória estruturada

`conversation_state.core` (campos universais do núcleo) e `conversation_state.dados` (schema do fluxo). Todo campo usa o envelope:

```json
{"valor": "…", "fonte": "confirmado|inferido|documento|externo",
 "confianca": 0.93, "confirmado_em": "2026-11-16T10:00:00-03:00", "mensagem_origem": "<message uuid>"}
```

Matriz de sobrescrita aplicada pelo `StateMutator` (linha = valor novo, coluna = valor atual):

| novo \ atual | vazio | inferido | documento | externo | confirmado |
|---|---|---|---|---|---|
| inferido | grava | grava se confiança maior | não grava | não grava | **nunca** |
| documento | grava | grava | grava (doc mais recente) | grava | não grava; se divergir → evento `divergencia` |
| externo | grava | grava | evento `divergencia` | grava | não grava; evento `divergencia` |
| confirmado | grava | grava | grava; se divergir → evento `divergencia` | grava | só com classe `correcao` ou confirmação explícita prevista pelo fluxo |

Cada mutação aceita gera um `state_events` com antes, depois, origem e motivo. Mutações recusadas também são registradas (com `reason = recusada:<regra>`), o que ajuda a depurar.

O histórico enviado ao modelo é composto pelas **últimas N interações** (padrão 30). Uma interação é o bloco de mensagens do cliente mais a resposta da Ane. As mensagens de atendente humano entram marcadas como `atendente`. O estado estruturado vai sempre completo (mas só os campos que o fluxo declara), para que a memória de longo prazo não dependa do tamanho do histórico.

---

## 11. Pipeline de mídia

### 11.1 Etapas

```
FetchAndAnalyzeAttachmentJob (fila media)
 1. Obter bytes
    • URL: só https (configurável); resolve o DNS e bloqueia IPs privados, loopback, link-local,
      CGNAT e metadados (169.254.169.254); fixa o IP resolvido (CURLOPT_RESOLVE); revalida cada redirect (máx. 3);
      download em streaming com teto de bytes; timeout de conexão e total; respeita expires_at.
    • Multipart: mesmo teto de tamanho.
 2. Identificar pelo conteúdo: finfo/magic bytes → jpeg|png|webp|heic|pdf; o resto → formato_nao_suportado.
    Extensão ou mime declarado diferente do real → registrado (arquivo renomeado), segue pelo tipo real.
 3. sha256 → mesmo hash na mesma conversa → reaproveita a media_analysis (problema `duplicado` informado ao fluxo).
 4. Sanitizar e guardar: Imagick autoOrient + strip (remove EXIF/GPS); HEIC → JPEG.
    O original vai para o disco privado `media` (local por enquanto; S3 depois só por configuração, D-20)
    e a versão sanitizada é usada para análise.
 5. PDF: qpdf --is-encrypted (→ protegido_por_senha); pdfinfo (páginas > limite → muito_grande);
    pdftotext -layout por página (camada de texto); pdftoppm -r {dpi} → uma imagem por página.
    Erro de parse → arquivo_corrompido.
 6. Métricas determinísticas por imagem: resolução, variância do Laplaciano (foco), histograma (escuro),
    proporção de pixels saturados (reflexo), detecção aproximada de bordas e cantos.
 7. Classificação (visão, resolução baixa, barata): fatura_energia | documento_identidade |
    outro_documento | sem_relacao | ilegivel + subtipo + lado + sinais de qualidade (cortado, foto_de_tela…).
 8. Extração (visão, resolução alta, schema estrito por tipo, SEM ferramentas).
 9. Cruzamento com a camada de texto (PDF): valor divergente rebaixa a confiança do campo.
    Segunda passada opcional (recorte ou DPI maior) para campos com confiança baixa,
    limitada por param(midia.max_passadas).
10. Validação determinística: CPF/CNPJ (dígitos), datas, validade, mês de referência × idade máxima,
    coerência (vencimento ≥ referência etc.).
11. Qualidade = métricas (6) + sinais do modelo (7) → problemas[] padronizados.
12. Persistência em media_analyses + atualização do registro de documentos da conversa
    + MediaEvent para o turno.
```

As etapas 7 e 8 são separadas de propósito: a classificação em resolução baixa custa pouco e descarta logo selfie, meme e foto ilegível; a extração usa um schema estrito e específico do tipo. Um parâmetro permite juntar as duas numa única chamada se o custo medido justificar.

### 11.2 Documentos multipágina e frente/verso

- Cada página do PDF é analisada como uma unidade (`media_analyses.page`). Um PDF com frente e verso gera duas análises.
- O registro por conversa (`core.documentos.identidade`) guarda `frente: {analysis_id, ...}` e `verso: {...}`, preenchidos com qualquer análise válida, venha da mesma mensagem ou de mensagens separadas. Há também os valores `lado: ambos` (documento aberto, CNH antiga) e `lado: desconhecido`.
- Fatura com páginas obrigatórias: o fluxo declara quais campos são obrigatórios. Se eles não estiverem em nenhuma página → `incompleto`.

### 11.3 Conferência de nomes

`normalizar` (minúsculas, sem acento, sem `de/da/do/das/dos/e`, espaços colapsados) → tokens → pontuação = combinação de Jaro-Winkler sobre a sequência inteira e casamento de tokens (tolera nome do meio ausente e abreviação `M.`). Resultado `igual | provavelmente_igual | diferente` com limiares em `flow_parameters`. Emite só o evento `conferencia_nome`; quem decide é o fluxo.

### 11.4 Segurança

- A chamada de extração não tem ferramentas, usa schema estrito e a saída é validada de novo no backend. O prompt delimita o conteúdo do arquivo como dado. Se houver texto com aparência de instrução, o sistema registra o sinal `texto_instrucional_detectado`, que não tem nenhum efeito sobre o fluxo.
- Os campos extraídos vão para a coluna criptografada. Logs e painel mostram CPF mascarado (`***.456.789-**`). Ver o original exige a permissão `pii.reveal` e gera um registro em `audit_logs`.
- Pré-visualização no painel: URL assinada de 5 min, com acesso registrado.

---

## 12. Camada LLM

### 12.1 Interface

```php
interface LlmProvider {
    public function generate(LlmRequest $request): LlmResponse;   // texto ou JSON com schema, imagens, cache key
    public function embed(EmbeddingRequest $request): EmbeddingResponse;
}
```

`LlmRequest` carrega: slot, modelo, mensagens em camadas, `response_schema` (opcional), imagens, `prompt_cache_key`, `max_output_tokens` e opções. O `ModelRouter` traduz as opções de acordo com o **mapa de capacidades** do modelo (`config/ane.php` → `models.*`: `reasoning_effort`, `temperature`, `structured_output`, `vision`, `prompt_cache_key`, `max_context`). Um parâmetro que o modelo não aceita é removido e registrado, nunca enviado às cegas.

Implementação: `OpenAiProvider` sobre o cliente HTTP do Laravel (Responses API), com timeouts, retentativas (429/5xx com `Retry-After`), disjuntor por modelo em Redis e modelo de contingência opcional por slot.

### 12.2 Slots

| Slot | Uso | Chamadas por turno |
|---|---|---|
| `MODEL_INTERPRETER` | JSON de interpretação (§9 do prompt) | 1 (+1 reparo se o JSON vier inválido) |
| `MODEL_RESPONDER` | Mensagens adaptáveis, respostas a dúvidas | 0–1 (+1 regeneração pelo validador) |
| `MODEL_MEDIA` | Classificação e extração | por anexo, na fila `media` |
| `MODEL_KNOWLEDGE` | Embeddings e, se necessário, reformulação de consulta | 0–1 |

Um turno simples com template exato custa **uma** chamada ao modelo.

### 12.3 Layout do prompt (pensado em cache)

```
[1] núcleo (estático por versão de prompt)        ← maior bloco e o mais reaproveitado
[2] fluxo compilado resumido (estático por versão de fluxo)
[3] instruções da etapa atual
[4] estado estruturado (somente os campos declarados)
[5] histórico (N interações)
[6] mensagens novas + eventos de mídia (dados, delimitados)
```

`prompt_cache_key = hash(tenant, prompt_version, flow_version)`. O sistema registra `cached_tokens` em `llm_calls` e expõe a taxa de acerto de cache no painel de custos. Hierarquia: núcleo > fluxo > etapa. Instruções de etapa que contradizem regras do núcleo são detectadas por regras simples no `FlowValidator` e registradas como aviso.

---

## 13. Conhecimento e ferramentas

- Documentos aprovados → chunks de cerca de 500 tokens com sobreposição → embeddings (`MODEL_KNOWLEDGE`) → `knowledge_chunks` (HNSW). A busca é sempre filtrada por tenant e por documentos `approved`.
- `KnowledgeRetriever::search(query, k, limiar)`. Abaixo do limiar, o retorno é `sem_base`, e o Responder **não pode** responder com conteúdo; usa o template `vou_confirmar` ou a ação de handoff, conforme o parâmetro.
- Ferramentas: `Tool { name, description, inputSchema, handle() }`, com limite por turno (`ferramentas.max_por_turno`) e cache por `(tool, input_hash, kb_version)`. Toda chamada vai para `tool_calls`.
- Calculadoras e playbooks chegam junto com o fluxo comercial (§18 do prompt). Nesta fase só existe o registro, com uma calculadora fictícia usada nos testes.

---

## 14. Validador de saída

Executado sobre o plano de mensagens final, antes do commit:

| Regra | Fonte da configuração |
|---|---|
| Número e tamanho das mensagens | `flow_parameters` (`saida.max_mensagens = 2`, `saida.max_caracteres`) |
| Termos e padrões proibidos | `output_rules` por tenant (lista e regex) |
| Pedido de documento fora de etapa permitida | `permite_solicitar_midia` da etapa + classificador de intenção leve (regex e palavras-chave; LLM só se configurado) |
| Menção a IA ou sistemas internos fora da política | `tenants.settings.identidade` + lista de termos (n8n, prompt, sistema, modelo…) |
| Vazamento de instruções | Similaridade por n-gramas com os prompts ativos acima do limiar |
| Dados de outra conversa | Busca de CPFs, telefones e e-mails da saída × dados desta conversa |
| Vazia ou fora do idioma | Detector de idioma leve + regra de não vazia |

Mensagens em `modo: exato` passam pelo validador apenas para registro (o template já foi aprovado). Se uma regra falhar: regenera uma vez com o motivo → template de contingência → handoff. Tudo é registrado no turno.

---

## 15. Handoff, custos e observabilidade

- **Handoff:** gatilhos no fluxo (`gatilhos_globais`, `ao_estourar_tentativas`) e no núcleo (falhas repetidas do modelo ou da mídia). Gera `actions[{type: handoff, reason}]`, `human_handoffs` e `status = humano`. Em `humano`, as mensagens são registradas e nenhum turno é aberto. `resume` recoloca a conversa em `em_andamento` (ou `aguardando_cliente`) e preserva a etapa.
- **Custos:** `llm_calls` e `media_analyses` → agregados em `turns.cost_micros` e `conversations.cost_total_micros`. Painel de custos por tenant, conversa e período, com taxa de cache.
- **Logs:** JSON (Monolog) com `correlation_id` = id da mensagem, `turn_id` e `tenant`. `PiiMasker` em todos os processadores de log.
- **Health:** `/api/health` (PG, Redis, atraso das filas, batimento do scheduler; D-89). Horizon para as filas; Sentry opcional por variável de ambiente, sem dados pessoais (D-90). Operação: [`OPERACAO.md`](OPERACAO.md).

---

## 16. Segurança, multi-tenant e LGPD

- **Isolamento em três camadas:** (1) `TenantContext` + *global scope* em todo model de domínio, com exceção explícita se uma consulta rodar sem tenant; (2) FKs compostas `(tenant_id, id)`; (3) testes de isolamento que tentam ler e escrever entre tenants por API, job e painel. Row Level Security do Postgres fica como opção (D-12).
- Chaves de API: formato `ane_live_<prefixo>_<segredo>`. Só o prefixo e o hash são guardados, e a chave completa é exibida uma única vez.
- Segredos só em variáveis de ambiente. `APP_KEY` para *encrypted casts*, com rotação via `APP_PREVIOUS_KEYS`.
- LGPD: retenção do original (padrão 30 dias, D-06), comando e tela de exclusão por titular (apaga arquivos, criptografa ou anonimiza conteúdo, mantém registros de custo sem dados pessoais) e registro de cada exclusão.
- Provedor de IA: usar a configuração sem retenção e sem treino, se estiver contratada (Q9). Enviar ao modelo só o necessário.

---

## 17. Painel administrativo

> **Substituído (16/12/2026):** o painel agora é o painel React em `/painel/{tenant}` (Inertia + React), descrito em [`AGENTES.md`](AGENTES.md) §10 e decisões D-106, D-114 e D-115. O texto abaixo é o histórico da Fase 7 (Filament).

Recursos: Conversas (lista com filtros; detalhe com linha do tempo de mensagens e anexos, estado com diff, transições, análises, chamadas LLM e ferramentas, erros), Edição de estado com motivo obrigatório, Fluxos (editor YAML com validação ao vivo, diff entre versões, publicar e *rollback*, migração de conversas), Parâmetros, Templates, Prompts, Regras de saída, Conhecimento, Entregas (dead-letter e reentrega), Handoffs, Custos, Usuários e perfis, Auditoria.

**Simulador:** no próprio tenant, pelo `api_client` interno `simulador` (sem callback), com conversas `simulador:<id>` (D-80). O chat do painel chama o mesmo `MessageIngestor` e lê as respostas do banco. Um tenant `sandbox` separado continua possível. **Dry-run:** reexecuta um turno histórico com `dry_run = true` contra a versão de fluxo escolhida, com prompts e parâmetros atuais e o estado atual da conversa (D-79). O resultado vai para um turno com `dry_run`, nunca para o estado nem para as entregas, e é exibido em diff com o turno original.

**Implementado na Fase 7** (painel reduzido, ver plano revisado em DECISIONS): conversas e detalhe, edição de estado, revelação auditada de dados pessoais, handoff/resume (com `conversation.status_changed`), fluxos, parâmetros, templates, conhecimento, entregas, simulador, dry-run, usuários e perfis, auditoria e custos no painel inicial. Pendentes: editor de prompts e regras de saída, custos por período, tenants e clientes de API pelo painel, exclusão LGPD (D-86).

Código: `app/Filament` (telas), `app/Domain/Panel` (regras: `StateEditor`, `TemplateEditor`, `ParameterEditor`, `DryRunner`, `Simulator`, `AuditLogger`, `PiiMasker`), `app/Http/Middleware/SetPanelTenant.php`.

---

## 18. Estratégia de testes

- **Pest**, com PostgreSQL e Redis reais via serviços do compose (CI com os mesmos containers). `RefreshDatabase` com transação por teste. Para os testes de concorrência e de `superseded`, que precisam de commits reais, há uma suíte separada com `DatabaseMigrations`.
- `FakeLlmProvider`: respostas roteirizadas por cenário (fila de respostas e asserts sobre o prompt enviado), simulação de timeout, JSON inválido e 5xx.
- **Fixture de fluxo** neutro (§8.1) em `tests/Fixtures/flows/fixture_neutro.yaml`.
- **Mídia sintética**: imagens geradas por script (`tests/Fixtures/media/generate.php`) com dados fictícios e CPFs válidos de teste, além de distorções programáticas (rotação, corte, desfoque, escurecimento, reflexo) e PDFs com e sem texto, com senha, multipágina e HEIC. Nenhum documento real entra no repositório (regra no CI que bloqueia binários fora de `tests/Fixtures/media/generated`).
- **Evals** (`tests/Evals`, grupo `evals`, fora do CI padrão): conjunto pequeno com o modelo real, rodado sob demanda ou à noite, com relatório de acerto de classificação e extração e de custo.
- **CI:** Pint, Larastan nível 8, Pest e cobertura dos domínios `Flow`, `Memory` e `Delivery`.

Os 15 cenários de fluxo e memória e a lista de mídia da §16 do prompt viram testes nomeados um a um, e o `docs/TESTING.md` da Fase 1 mapeia cada cenário ao seu arquivo.

---

## 19. Migração do n8n

> **Cancelada (D-87, 19/11/2026):** não haverá importação nem modo sombra comparativo com o n8n. A seção fica como registro.

1. `php artisan ane:import-n8n --source=<export> --tenant=...`: importa o histórico e o estado (formato a definir com amostras, Q6) como `state_events` de origem `importacao`, com mapeamento de etapas antigas para o novo fluxo.
2. **Modo sombra:** `shadow: true` → processamento completo, entrega com `shadow_suppressed`. Relatório (`ane:shadow-report`) comparando a etapa e a resposta do n8n (enviadas pelo chamador em `context`) com as do núcleo.
3. **Replay:** `ane:replay conversas.jsonl --expect-transitions` roda em dry-run e compara as transições.
4. **Virada:** *feature flag* por tenant ou por percentual (hash estável da `conversation_key`). A volta é imediata, porque o chamador decide para onde enviar.

---

## 20. Estrutura de pastas

```
app/
  Domain/
    Tenancy/        TenantContext, BelongsToTenant, Models/Tenant, ApiClient
    Conversation/   MessageIngestor, TurnScheduler, TurnOrchestrator, ConversationLock,
                    ConversationKey, PhoneNormalizer, Models/, Data/
    Memory/         HistoryLoader, StateRepository, StateMutator, Data/FieldValue
    Flow/           FlowLoader, FlowValidator, FlowCompiler, FlowEngine, ConditionEvaluator,
                    ParameterResolver, Calculators/{Calculator.php, Registry.php}, Data/TurnDecision
    Llm/            Contracts/LlmProvider, Providers/{OpenAiProvider, FakeLlmProvider},
                    ModelRouter, CircuitBreaker, PromptBuilder, Interpreter, Responder, CostMeter
    Media/          AttachmentFetcher, SsrfGuard, MediaPipeline, Processors/{ImageProcessor, PdfProcessor,
                    AudioProcessor}, Quality/, Extraction/Schemas/, Validators/{Cpf, Cnpj, Dates},
                    NameMatcher, DocumentRegistry
    Knowledge/      KnowledgeIndexer, KnowledgeRetriever, Tools/{Tool, ToolRegistry}
    Delivery/       OutboxWriter, DeliveryDispatcher, Signer, OutputValidator, Rules/
    Observability/  TurnTelemetry, PiiMasker
  Http/Api/V1/      Controllers/, Requests/, Resources/, Middleware/{AuthenticateApiClient, RequestId}
  Jobs/             ProcessTurnJob, FetchAndAnalyzeAttachmentJob, DeliverJob, IndexKnowledgeVersionJob
  Console/Commands/ ane:import-n8n, ane:replay, ane:shadow-report, ane:flow:publish, ane:purge
  Filament/         Resources/, Pages/{Simulator, CostDashboard}
config/ane.php      modelos e capacidades, filas, padrões técnicos (nada de regra de negócio)
database/migrations/
flows/              fluxos versionados em arquivo (importáveis)
tests/              Unit/, Feature/, Concurrency/, Evals/, Fixtures/{flows, media}
docs/               ARCHITECTURE.md, DECISIONS.md, openapi.yaml, TESTING.md (Fase 1)
docker/             Dockerfile (php-fpm + poppler + qpdf + imagick/heif), nginx
compose.yaml        app, worker (horizon), scheduler, postgres (pgvector), redis
```

---

## 21. Riscos

| Risco | Impacto | Mitigação |
|---|---|---|
| Nome e capacidades do modelo padrão (`gpt-6.1-terra`) não confirmados | Parâmetros recusados, custo errado | Mapa de capacidades + teste de fumaça na Fase 4; preço em `model_prices` (Q1). |
| Pooler de conexões (PgBouncer) em modo transação, se for usado em produção | Advisory locks de sessão não funcionam | Usar só `pg_advisory_xact_lock` (de transação) e `FOR UPDATE`. |
| Arquivos em disco local | Não escala para vários servidores; sem criptografia em repouso | Resolvido: disco `media_s3` com SSE (D-88); o local fica para desenvolvimento. |
| Precisão da extração em fotos ruins | Avanço com dado errado | Confiança por campo, cruzamento com o texto do PDF, dados de documento nunca viram `confirmado` sozinhos, e o fluxo decide quando pedir confirmação. |
| Custo de visão em PDFs multipágina | Custo alto por conversa | Classificação em baixa resolução, limite de páginas, deduplicação por hash e custo por análise visível no painel. |
| Ordem e atraso de callbacks quando o chamador fica fora | Conversa trava atrás de uma entrega | Ordem por `delivery_seq` com timeout configurável e alerta de dead-letter. |
| Debounce aumenta a latência percebida | Resposta mais lenta | Janela parametrizável; `delay_ms` sugerido nas mensagens para o chamador simular digitação. |
| Mudança no fluxo durante conversas longas | Estado inconsistente | Versão fixa por conversa + migração explícita com mapa validado. |
| Prompt injection via texto do cliente ou de documentos | Vazamento ou desvio | Sem ferramentas na extração, schema estrito, o motor decide, validador de vazamento, sinal `tentativa_extrair_instrucoes`. |
| Docker ausente na máquina de desenvolvimento | Ambiente diferente do de produção | Podman 5.8 com `compose.yaml` compatível. |

As perguntas em aberto estão em [`DECISIONS.md`](DECISIONS.md#perguntas-em-aberto).
