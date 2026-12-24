# Testes

## Como rodar

```sh
podman compose up -d postgres redis
./vendor/bin/pest
```

- PostgreSQL e Redis **reais** (banco `ane_test`; Redis bancos 14 e 15, limpos a cada teste). Nada de SQLite nem cache em memória.
- Jobs são capturados (`Queue::fake`) e executados explicitamente pelos testes, para controlar o relógio (debounce) e a ordem.
- Dublês existem só em `tests/Support`: `FakeLlmProvider` (mídia e embeddings), `FakeChatDriver` (provedores dos agentes, com fila de respostas e registro dos pedidos), `AgentFlow` (provedor falso + agentes publicados + fluxo ativo) e `ScriptedTurnHandler`.
- Callbacks: o destino HTTP é simulado com `Http::fake` (é o sistema do chamador, externo ao núcleo).
- Na imagem PHP 8.4: `podman compose run --rm --no-deps -T -e DB_HOST=postgres -e DB_PORT=5432 -e REDIS_HOST=redis -e REDIS_PORT=6379 app ./vendor/bin/pest`, ou, com o ambiente de pé, `podman exec ane-nucleo_app_1 ./vendor/bin/pest`
- A suíte `Concurrency` abre processos filhos que usam o ambiente do container, e não o `phpunit.xml`: rode com `podman exec -e APP_ENV=testing -e DB_DATABASE=ane_test -e REDIS_DB=14 -e REDIS_CACHE_DB=15 ane-nucleo_app_1 ./vendor/bin/pest --testsuite=Concurrency`.
- **Trava:** os testes recriam o banco e esvaziam o Redis. `phpunit.xml` força `ane_test` e os bancos 14 e 15 mesmo dentro do container, e `tests/Support/GuardsTestDatabase` recusa rodar se a configuração final apontar para outro lugar (D-145).

## Plataforma de agentes (fases B a D)

Provedores falsos (`FakeChatDriver`) no lugar dos modelos; o resto é real (PostgreSQL, Redis, orquestrador, outbox). Os cenários do motor YAML (§16 do prompt) saíram com ele (D-103): o comportamento da conversa agora é definido pelos agentes de cada fluxo.

| Caso | Onde |
|---|---|
| Drivers: OpenAI (Responses, streaming, raciocínio), Anthropic (SDK, pensamento adaptativo, esforço), OpenRouter e compatível (Chat Completions, ferramentas, custo informado) | `Ai/DriversTest` |
| Gateway: custo pelo preço do modelo ou do provedor, falhas registradas, JSON por instrução, teto de saída; catálogo e tela de provedores (chave nunca vai ao navegador) | `Ai/ProvidersPanelTest` |
| Agentes: identificador único, só modelos habilitados, geração de prompt (com etapas, vizinhos e campos do fluxo), versões imutáveis, restauração, diff, teste em chat, perfis | `Ai/AgentsPanelTest` |
| Turno com um agente: etapa classificada, dados com fonte, notas, execução com passos e eventos, custo, prompt + contrato | `Ai/AgentEngineTest` |
| Passagem de vez com resumo e retomada no responsável; consulta a outro agente como ferramenta | `AgentEngineTest` |
| Saída fora do contrato (nova tentativa; persistindo, turno reagendado); ciclo de passagens; limite de custo; sem fluxo ativo | `AgentEngineTest` |
| Modelo de contingência do agente; saída `erro` até um agente de contingência; validador com reescrita e resposta padrão | `AgentEngineTest` |
| Condição por dados, transformar (mensagem fixa, etapa); nó Mídia aplicando campos do documento sem expor valores no resumo | `AgentEngineTest` |
| Grafo inválido não publica; prompts marcados como desatualizados quando a vizinhança muda; transmissão ao vivo nos canais privados | `AgentEngineTest` |
| **Ponta a ponta** com os drivers reais de OpenAI, OpenRouter e Anthropic (só o HTTP simulado): `POST /messages` → Recepção passa a vez → Especialista consulta o Analista → resposta → callback assinado com as três mensagens → `GET /conversations` com etapa, responsável e versão → turno seguinte retoma no responsável → execução e custos no painel; custo por provedor (catálogo e informado pelo OpenRouter) | `EndToEnd/MultiAgentPlatformTest` |
| Reverb fora: o turno conclui, a transmissão é abandonada na primeira falha e os eventos ficam gravados | `MultiAgentPlatformTest` |
| Telas Fluxos e Execuções: criar, autosave com problemas, publicar/ativar/restaurar/arquivar, perfis; lista e detalhe da execução (passos, eventos, mensagens do cliente), filtros, reexecução em teste, isolamento por tenant | `Ai/WorkflowsPanelTest` |
| Turnos: debounce, mensagens durante o processamento, `superseded`, falhas com backoff e desistência sem resposta | `Turn/TurnLifecycleTest` |

### Mídia (§16 do prompt) — Fase 5

Arquivos sintéticos gerados por `tests/Support/SyntheticMedia.php` (nenhum documento real); o modelo de visão é roteirizado.

| Caso | Onde |
|---|---|
| Foto torta (EXIF), desfocada, escura, com reflexo, cortada | `Media/MediaPipelineTest` (qualidade), `Unit/Media` |
| PDF multipágina com texto (fatura), cruzamento com o texto, 2ª passada | `MediaPipelineTest` |
| PDF escaneado | `MediaPipelineTest` |
| PDF com senha, HEIC | `MediaPipelineTest` (rodam no container; pulados sem `qpdf`/`libheif`) |
| Arquivo gigante, dimensão/pixels demais, renamed (extensão falsa), corrompido, formato não suportado | `MediaPipelineTest` |
| Imagem sem relação | `MediaPipelineTest` |
| Nome diferente entre documento e cliente | `Unit/Media` (conferência) |
| CPF inválido, documento vencido, fatura antiga | `Unit/Media` |
| Instrução maliciosa dentro da imagem | `MediaPipelineTest` |
| Mesmo arquivo duas vezes | `MediaPipelineTest` |
| Download por URL, SSRF (inclusive via redirect), EXIF/GPS removido do arquivo guardado | `MediaPipelineTest`, `Unit/Media` |
| Retenção (expurgo do arquivo, campos mantidos) | `Media/RetentionTest` |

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
| Formato da chamada de embeddings (lote, ordem, dimensão) | `Llm/OpenAiProviderTest` |


### Painel React — conversas, entregas, base, simulador, usuários, auditoria, custos (fase F)

Testes HTTP com asserções do Inertia (`assertInertia`) em `/painel/{slug}`; `tests/Support/Panel.php` cria usuários por perfil. Consultas diretas ao banco depois de uma requisição usam `asTenant` (a requisição limpa o tenant atual).

| Caso | Onde |
|---|---|
| Todas as páginas abrem; `/admin` redireciona; isolamento por tenant (URL e listas); usuário inativo sai; perfis sem acesso a usuários/auditoria/simulador | `Panel/PanelAccessTest` |
| Dados pessoais mascarados nas props; revelar com permissão, motivo e auditoria; expira em 15 min | `Panel/ConversationPanelTest` |
| Edição de estado (validação pelo schema, etapa, `state_events` de origem painel, auditoria); leitura não edita | `ConversationPanelTest` |
| Dry-run com uma versão do fluxo: mesmo resultado sem tocar no estado nem nas entregas; execução marcada como dry-run; histórico sem o que veio depois | `ConversationPanelTest` |
| Base de conhecimento: cadastrar, indexar, aprovar, nova versão, aposentar; só admin edita | `Panel/KnowledgePanelTest` |
| Reentrega de entrega morta (motivo, auditoria, só uma vez); criação e edição de usuário (painel e `ane:user:create`), admin não se rebaixa; auditoria; custos e início | `PanelAccessTest` |
| Simulador pelo pipeline da API (texto, anexo, nova conversa); pré-visualização de anexo com URL assinada, expiração, outro tenant | `PanelAccessTest` |

### Produção (S3 e endurecimento)

| Caso | Onde |
|---|---|
| Mídia no S3 real (SeaweedFS do compose): ingestão, análise, arquivo sem EXIF, pré-visualização; `ane:media:move-disk` local → S3 (idempotente) e expurgo no S3 | `Storage/S3MediaTest` — só com `ANE_TEST_S3_ENDPOINT=http://127.0.0.1:58333` e `podman compose up -d s3` |
| Health com fila atrasada e scheduler parado; Reverb informativo (`tempo_real`), sem degradar | `Api/AuthAndHealthTest` |
| Máscara de dados pessoais nos logs e no Sentry | `Unit/Logging/MaskPiiProcessorTest` |
| Conexão com a chave do servidor (`.env`): nada no banco, troca na hora, volta para chave própria; driver envia a chave do `.env`; `ane:provider:connect` | `Ai/ProvidersPanelTest` |
| Claude Code com o plano pessoal: `claude -p` isolado, sem chave de API, ferramentas pelo schema, desligado em produção | `Ai/ClaudeCodeDriverTest` |
| Preços de referência da OpenAI/Anthropic, correlação de nomes e catálogo do OpenRouter; Claude Code custa zero | `Ai/ProvidersPanelTest` |
| Supervisão: revisão do turno, bronca no contexto dos próximos turnos, correção ao cliente (enviada, desligada, atrasada), ferramentas, fora do fluxo, painel | `Ai/SupervisionTest` |
| Gestão: relatório do gerente, retornos aos supervisores, validação e deduplicação de propostas, aprovação (prompt, parâmetro, base), obsoleta, rascunho bloqueia, recusa, gatilhos (erro repetido, periódico), gerente fora da revisão de turnos, painel | `Ai/ManagementTest` |
| Gestão com fluxos: ferramentas só com `editar_fluxos`, só edita os próprios, cópia do ativo, proposta de ativação (obsoleta, publica e ativa) | `Ai/ManagementTest` |
| Conversas de teste do agente gravadas por pessoa, histórico, falha sem voltar ao modelo | `Ai/AgentsPanelTest` |
| Documento personalizado no nó Mídia (classificação, extração, obrigatórios, validação do fluxo) | `Media/MediaPipelineTest` |
| Assistente do painel: edita rascunho, confirmação publica, evento volta ao modelo, fluxo novo e ativação, erros de ferramenta e do modelo, só admin, conversas por pessoa | `Ai/AssistantTest` |
| Anexos na conversa de teste: imagem e PDF viram imagem para modelo com visão, texto do PDF junto, miniatura, recusa de outro formato, apagar limpa os arquivos, modelo sem visão recebe só a etiqueta | `Ai/AgentsPanelTest` |
| Supervisão nas conversas de teste (modo local): desligada por padrão, liga nas Configurações, revisão sem amostragem, retorno ao agente, correção na conversa ou atrasada, orientação no prompt do teste, bloqueada fora do modo local | `Ai/TestChatSupervisionTest` |
| Equipes: índices, classificação, pesquisa de satisfação, agenda e escala das reuniões, metas, sugestão de modelo com aprovação, escritório, telas e perfis | `Ai/TeamTest` |
| Arquivos na base: PDF com texto sem modelo, imagem lida por modelo com visão e máscara de dados pessoais, recusas, falha do modelo, arquivo original só para admin, chave da OpenAI do painel como alternativa ao .env | `Knowledge/KnowledgeFilesTest` |
| Envio em lote na base: um documento por arquivo, título do nome do arquivo ou informado, erro por arquivo sem parar os outros, só admin | `Knowledge/KnowledgeFilesTest` |
| Pastas e etiquetas: criar, subpasta, ciclo recusado, apagar só vazia, organizar documento, etiquetas normalizadas no cadastro, no lote e na edição, busca filtrada por etiqueta | `Knowledge/KnowledgeFilesTest`, `Knowledge/KnowledgeBaseTest` |
| `ane:check-production` (falhas, configuração completa, disco que devolve conteúdo diferente, tempo real, tenant pronto para responder) | `CheckProductionTest` |
| Cabeçalhos de segurança, acesso ao Horizon, proxies confiáveis | `HardeningTest` |

A imagem de produção foi verificada subindo `compose.prod.yaml` (migrations, health, painel com cookies seguros, estáticos pelo nginx, turno processado pelo Horizon, logs sem telefone) e o backup com `scripts/pg-backup.sh` + `scripts/pg-restore-check.sh`.
