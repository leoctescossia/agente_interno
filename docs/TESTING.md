# Testes

## Como rodar

```sh
podman compose up -d postgres redis
./vendor/bin/pest
```

- PostgreSQL e Redis **reais** (banco `ane_test`; Redis bancos 14 e 15, limpos a cada teste). Nada de SQLite nem cache em memória.
- Jobs são capturados (`Queue::fake`) e executados explicitamente pelos testes, para controlar o relógio (debounce) e a ordem.
- Dublês existem só em `tests/Support`: `FakeLlmProvider` (provedor de LLM roteirizado, ligado por padrão em todos os testes), `ScriptedInterpreter` e `ScriptedTurnHandler`.
- **Evals com o modelo real:** `ANE_RUN_EVALS=1 OPENAI_API_KEY=... ./vendor/bin/pest --testsuite=Evals` (fora da suíte padrão; custam dinheiro).
- Callbacks: o destino HTTP é simulado com `Http::fake` (é o sistema do chamador, externo ao núcleo).
- Na imagem PHP 8.4: `podman compose run --rm --no-deps -T -e DB_HOST=postgres -e DB_PORT=5432 -e REDIS_HOST=redis -e REDIS_PORT=6379 app ./vendor/bin/pest`

## Cobertura dos cenários do prompt (§16) — situação após a Fase 3

Fluxo e memória usam o fluxo fixture neutro (`tests/Fixtures/flows/fixture_neutro.yaml`) e o `ScriptedInterpreter` (no lugar do LLM até a Fase 4).

| # | Cenário | Situação | Onde |
|---|---|---|---|
| 1 | Cliente que responde normalmente | **Coberto** | `Flow/FlowEngineTest` (1), `Flow/FlowTurnEndToEndTest` |
| 2 | Perguntas entre etapas | **Coberto** | `FlowEngineTest` (2), `FlowTurnEndToEndTest` |
| 3 | Mudança de assunto | **Coberto** (motor). Qualidade da classificação: evals da Fase 4 | `FlowEngineTest` (3) |
| 4 | Várias mensagens seguidas | **Coberto** | `Turn/TurnLifecycleTest` |
| 5 | Mensagem nova durante o processamento | **Coberto** | `TurnLifecycleTest` |
| 6 | Dado informado antes de ser pedido | **Coberto** | `FlowEngineTest` (6) |
| 7 | Correção de dado confirmado | **Coberto** (com e sem correção explícita) | `FlowEngineTest` (7), `Unit/Memory/StateMutatorTest` |
| 8 | Baixa confiança | **Coberto** | `FlowEngineTest` (8) |
| 9 | Cliente que volta após horas/dias | **Coberto** (`estado.tempo_inativo`) | `FlowEngineTest` (9) |
| 10 | Mais de 30 interações | **Coberto** (só as últimas N vão ao modelo, em ordem) | `Llm/InterpreterAndHistoryTest` |
| 11 | Reinício do worker durante um turno | **Coberto** | `TurnLifecycleTest`, `SweepersTest` |
| 12 | Falha do modelo, Redis, duplicada, concorrência | **Coberto** para fundação e motor (falha do interpretador não grava estado) | `TurnLifecycleTest`, `FlowTurnEndToEndTest` |
| 13 | Isolamento entre tenants e conversas | **Coberto** | `TenantIsolationTest` |
| 14 | Validador de saída; callback com retentativas | **Coberto** (cada regra, regeneração, contingência) | `Llm/OutputValidatorTest`, `Llm/ResponderAndTurnTest`, `CallbackDeliveryTest` |
| 15 | Handoff e retomada | **Coberto** (API e decidido pelo fluxo) | `ConversationApiTest`, `FlowTurnEndToEndTest` |

Também cobertos: matriz completa de sobrescrita, conflito de versão do estado (turno refeito), compilação (schema, referências, expressões proibidas, ciclos), versionamento (importar, publicar, rollback, migração com mapeamento) e precedência de parâmetros.

### Mídia (§16 do prompt) — Fase 5

Arquivos sintéticos gerados por `tests/Support/SyntheticMedia.php` (nenhum documento real); o modelo de visão é roteirizado.

| Caso | Onde |
|---|---|
| Foto torta (EXIF), desfocada, escura, com reflexo, cortada | `Media/MediaPipelineTest` (qualidade), `Unit/Media` |
| PDF multipágina com texto (fatura), cruzamento com o texto, 2ª passada | `MediaPipelineTest` |
| PDF escaneado | `MediaPipelineTest` |
| PDF com senha, HEIC | `MediaPipelineTest` (rodam no container; pulados sem `qpdf`/`libheif`) |
| Arquivo gigante, dimensão/pixels demais, renamed (extensão falsa), corrompido, formato não suportado | `MediaPipelineTest` |
| Fatura no lugar da identidade (tipo inesperado), imagem sem relação | `Media/MediaTurnTest`, `MediaPipelineTest` |
| Documento só com a frente; frente e verso em mensagens separadas; no mesmo PDF; de documentos diferentes | `MediaTurnTest` |
| Nome diferente entre documento e cliente | `MediaTurnTest`, `Unit/Media` (conferência) |
| CPF inválido, documento vencido, fatura antiga | `Unit/Media` |
| Instrução maliciosa dentro da imagem | `MediaPipelineTest` |
| Mesmo arquivo duas vezes | `MediaPipelineTest` |
| Download por URL, SSRF (inclusive via redirect), EXIF/GPS removido do arquivo guardado | `MediaPipelineTest`, `Unit/Media` |
| Falha repetida da análise → handoff; turno espera a análise e segue sem ela no prazo | `MediaTurnTest` |
| Retenção (expurgo do arquivo, campos mantidos) | `Media/RetentionTest` |

Em todos os cenários de turno, a etapa, o histórico e os dados confirmados são verificados.

## Concorrência real (suíte `Concurrency`)

Processos PHP separados (`tests/Concurrency/worker.php`) largam no mesmo instante contra o mesmo PostgreSQL e Redis; sem transação por teste (`DatabaseTruncation`), para os filhos enxergarem os dados.

| Caso | Resultado esperado |
|---|---|
| 8 processos com o mesmo `message_id` | uma mensagem; todos recebem o mesmo id; só um `created` |
| 8 mensagens diferentes criando a mesma conversa | uma conversa, `seq` 1 a 8 sem repetição, um turno aberto com todas |
| 4 workers executando o mesmo turno | um commit, uma resposta, uma entrega |

### Conhecimento e ferramentas — Fase 6

Embeddings determinísticos do `FakeLlmProvider` (saco de palavras com hash): textos com palavras em comum ficam próximos, o que basta para testar a busca no pgvector real.

| Caso | Onde |
|---|---|
| Divisão em trechos (limite, sobreposição, seção) | `Unit/ChunkerTest` |
| Indexação, custo do embedding, versão idempotente, falha → `failed` | `Knowledge/KnowledgeBaseTest` |
| Aprovação (só indexada; aposenta a anterior), busca só em aprovadas e só do próprio tenant, limiar, categorias | `KnowledgeBaseTest` |
| Ferramentas: registro em `tool_calls`, cache invalidado pela revisão da base, limite por turno, entrada inválida, falha | `KnowledgeBaseTest` |
| Dúvida com base (fontes citadas, etapa preservada), ancoragem barrando resposta sem fonte/inventada, base vazia, `sem_base_acao = handoff` | `Knowledge/KnowledgeTurnTest` |
| Formato da chamada de embeddings (lote, ordem, dimensão) | `Llm/OpenAiProviderTest` |


### Painel — Fase 7

Testes Livewire (`pestphp/pest-plugin-livewire`) e HTTP, com o tenant do painel definido como numa requisição em `/admin/{slug}` (`tests/Support/Panel.php`).

| Caso | Onde |
|---|---|
| Todas as páginas abrem; isolamento por tenant (URL e tabelas); usuário inativo; perfis sem acesso a usuários/auditoria | `Panel/PanelAccessTest` |
| Dados pessoais mascarados; revelar com permissão, motivo e auditoria | `Panel/ConversationPanelTest` |
| Edição de estado (validação pelo schema, etapa, `state_events` de origem painel, auditoria); leitura não edita | `ConversationPanelTest` |
| Handoff e resume pelo painel, com `conversation.status_changed` para o chamador | `ConversationPanelTest` |
| Dry-run: mesmo resultado sem tocar no estado nem nas entregas; histórico sem o que veio depois do turno original | `ConversationPanelTest` |
| Fluxo: editor recusa YAML inválido, importa rascunho, diff, publicar, rollback, migração com mapeamento | `Panel/ConfigPanelTest` |
| Template: nova versão ativa; recusa variável que a versão publicada não fornece | `ConfigPanelTest` |
| Parâmetros: tipo declarado, chave desconhecida recusada, efeito no snapshot, volta ao padrão | `ConfigPanelTest` |
| Base de conhecimento: cadastrar, indexar, aprovar, aposentar | `ConfigPanelTest` |
| Reentrega de entrega morta; criação de usuário (painel e `ane:user:create`); 2FA segue a configuração | `PanelAccessTest` |
| Simulador pelo pipeline da API (texto e anexo); pré-visualização de anexo com URL assinada, expiração, outro tenant | `PanelAccessTest` |

### Produção (S3 e endurecimento)

| Caso | Onde |
|---|---|
| Mídia no S3 real (SeaweedFS do compose): ingestão, análise, arquivo sem EXIF, pré-visualização; `ane:media:move-disk` local → S3 (idempotente) e expurgo no S3 | `Storage/S3MediaTest` — só com `ANE_TEST_S3_ENDPOINT=http://127.0.0.1:58333` e `podman compose up -d s3` |
| Health com fila atrasada e scheduler parado | `Api/AuthAndHealthTest` |
| Máscara de dados pessoais nos logs e no Sentry | `Unit/Logging/MaskPiiProcessorTest` |
| `ane:check-production` (falhas, configuração completa, disco que devolve conteúdo diferente) | `CheckProductionTest` |
| Cabeçalhos de segurança, acesso ao Horizon, proxies confiáveis | `HardeningTest` |

A imagem de produção foi verificada subindo `compose.prod.yaml` (migrations, health, painel com cookies seguros, estáticos pelo nginx, turno processado pelo Horizon, logs sem telefone) e o backup com `scripts/pg-backup.sh` + `scripts/pg-restore-check.sh`.
