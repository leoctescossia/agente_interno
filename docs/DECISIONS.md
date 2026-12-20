# Decisões

Legenda de status: **Proposto** (aguardando confirmação; se não houver resposta, o padrão é adotado no início da Fase 1) · **Confirmado** · **Alterado**.

## Decisões da §1 do prompt

| ID | Decisão | Padrão | Status |
|---|---|---|---|
| D-01 | Entrega das respostas | Callback HTTP assinado (HMAC-SHA256, cabeçalho `Ane-Signature`) por `api_client` + consulta por GET. | Proposto |
| D-02 | Modo síncrono | **Long-poll no `GET /messages/{id}?wait=N`** (máx. 25 s) em vez de `?wait=` no POST. Motivo: com debounce de 4 s, a resposta pertence a um turno que pode agrupar várias mensagens; prender o POST misturaria ingestão e processamento. | Proposto (ajuste ao prompt) |
| D-03 | Envio de anexos | URL temporária baixada pelo núcleo (com proteção SSRF) + upload multipart. | Proposto |
| D-04 | Banco | PostgreSQL 17 próprio + pgvector. | **Confirmado** (16/11/2026) |
| D-05 | Histórico enviado ao modelo | 30 interações (cliente + Ane), parâmetro `historico.interacoes`. | Proposto |
| D-06 | Retenção dos originais | 30 dias, depois só os campos extraídos. **Depende de validação jurídica/LGPD.** | Proposto |
| D-07 | Identidade | Não nega ser IA quando perguntada diretamente; oferece atendente humano. Parâmetro por tenant. | Proposto |
| D-08 | Áudio | Fora do escopo; interface `MediaProcessor` pronta, com `AudioProcessor` que devolve `formato_nao_suportado`. | Proposto |
| — | Idioma | pt-BR. | Proposto |

## Decisões técnicas da Fase 0

| ID | Decisão | Motivo | Status |
|---|---|---|---|
| D-09 | Condições do fluxo em **Symfony ExpressionLanguage** restrita (lista branca de variáveis e funções, compilada na publicação). | Legível no YAML editado no painel; segura porque nomes desconhecidos são recusados na publicação. JSON Logic é mais verboso para quem edita. | Proposto |
| D-10 | Tabela `turns` como entidade própria (não listada na §7 do prompt). | Necessária para debounce, `superseded`, reprocessamento, dry-run e custo por turno. | Proposto |
| D-11 | Regra `superseded` garantida por `SELECT … FOR UPDATE` na linha da conversa no commit; o lock Redis só evita trabalho em paralelo. | Correção sem depender do Redis (§14). | Proposto |
| D-12 | Isolamento: global scopes + FKs compostas `(tenant_id, id)` + testes. **RLS do Postgres não ativado** por padrão. | RLS com pooler e filas exige `SET LOCAL` em toda transação; dá para adicionar depois se for exigido. | Proposto |
| D-13 | Classificação e extração de mídia em **duas chamadas** (baixa e alta resolução), com opção de chamada única por parâmetro. | Descarta barato o que não é documento; schema estrito por tipo. | Proposto |
| D-14 | Erros no formato RFC 9457 (`application/problem+json`) com `code` estável. | Formato padrão e consistente. | Proposto |
| D-15 | Valores monetários em micro-USD (`bigint`). | Sem erro de ponto flutuante; conversão para BRL só na exibição. | Proposto |
| D-16 | Mensagem de entrada com campo `author` (`cliente` \| `atendente`). | Manter no histórico o que o atendente humano disse durante o handoff (ver Q5). | Proposto |
| D-17 | PHP 8.4 no container (a máquina local tem 8.5). | Compatibilidade de todo o ecossistema. A suíte passa nas duas versões. | **Confirmado** (Fase 1) |
| D-18 | Podman Compose no desenvolvimento (Docker não está instalado); `compose.yaml` compatível com os dois. | Ambiente local disponível. | Proposto |
| D-19 | Ordem de entrega por conversa (`delivery_seq`); a entrega `n+1` espera a `n`, com timeout configurável. | O cliente final não pode receber respostas fora de ordem. | Proposto |
| D-20 | Arquivos de mídia no **disco local privado** (`Storage`, disco `media`) por enquanto. Sem S3 nem MinIO no compose. | Orientação de 16/11/2026: não se preocupar com armazenamento agora. Todo acesso passa pelo `Storage`, e migrar para S3 é só configuração. | **Confirmado** |
| D-21 | `conversation_key` é tratada como um identificador opaco dentro do tenant (o tenant vem da chave de API); só o formato é validado. | A antiga Q3 foi descartada em 16/11/2026. | **Confirmado** |
| D-22 | **Prioridade:** geração de respostas (interpretador, plano, responder, validador) e etapas da análise de mídia. Detalhe em [`RESPOSTAS_E_ANALISES.md`](RESPOSTAS_E_ANALISES.md). | Orientação de 16/11/2026. Ver "Plano de fases revisado". | **Confirmado** |
| D-23 | Interpretação com **intenção principal + `intencoes_adicionais`**. | Uma mesma fala pode trazer dado e dúvida ("meu nome é João, mas tem custo?"). | Proposto |
| D-24 | No máximo **uma** chamada ao Responder por turno, redigindo todos os itens não exatos juntos; itens exatos nunca passam pelo LLM. | Coesão do texto e custo. | Proposto |
| D-25 | A análise de mídia roda por etapas retomáveis (`media_analyses.stages`) e **nunca** altera o estado da conversa; quem aplica o resultado é o turno, no commit. | Atomicidade (§4 do prompt) e economia nas retentativas. | Proposto |
| D-26 | Schemas de extração versionados no banco (`extraction_schemas`). | A lista de campos é extensível sem código (§8.3 do prompt). | Proposto |
| D-27 | Pest 4.x (não 5.x). | Pest 5 exige PHPUnit 13; o Laravel 13.42 ainda fixa o PHPUnit 12. | Fase 1 |
| D-28 | `superseded` detectado pela existência de um turno aberto na conversa (não por `last_seq`), e o turno aberto **mantém o próprio debounce**. | Mensagens de atendente também recebem `seq` e não devem invalidar turnos; se o cliente ainda está digitando, esperar a janela evita reprocessar várias vezes. | Fase 1 |
| D-29 | Contingência de lock com advisory lock de **sessão** do Postgres. | PostgreSQL próprio, sem pooler em modo transação (D-04); o lock precisa durar o turno inteiro, que não é uma transação. | Fase 1 |
| D-30 | Latência do debounce = janela + até ~2 s (fila do Redis agenda em segundos inteiros; job agendado arredondado para cima; worker bloqueia até 1 s). Medido: 4,9–6,2 s com janela de 4 s. | Para respostas mais rápidas, reduzir `debounce.window_ms` do tenant. | Fase 1 |
| D-31 | Até as Fases 3–4, o turno usa o `NoReplyTurnHandler`: recebe, agrupa e confirma, mas não responde (mensagens `no_reply`). | Comportamento real e explícito, sem respostas simuladas em produção. | Fase 1 |
| D-32 | O evento `conversation.status_changed` não é emitido quando a mudança vem do próprio chamador (`/handoff`, `/resume`); fica para mudanças vindas do painel (Fase 7). Handoff decidido pelo motor sai como ação no `response.ready`. | Evita eco para quem já sabe da mudança. | Fase 1 |
| D-33 | Datas com milissegundos no banco (`timestamptz(3)` e formato `Y-m-d H:i:s.vP` nos models). | O formato padrão do Laravel para Postgres descarta milissegundos, e o debounce e a ordem dependem deles. | Fase 1 |
| D-34 | Rate limit falha aberto se o Redis cair (registrado em log). | A ingestão deve continuar só com o PostgreSQL (P2). | Fase 1 |
| D-35 | O núcleo da Fase 2 (estado, matriz de sobrescrita, auditoria) foi feito junto com a Fase 3. Ficam pendentes da Fase 2: o carregador de histórico com N interações (vai para a Fase 4, onde é usado) e a suíte de concorrência com processos paralelos. | O motor depende do estado; o histórico só é usado pelo LLM. | Fase 3 |
| D-36 | Valor diferente para campo `confirmado` sem classe `correcao` é recusado e gera `divergencia` (o fluxo decide se pede confirmação). | §7 regra 3: sobrescrever confirmado exige correção explícita. | Fase 3 |
| D-37 | Com confiança abaixo do limiar, nenhum campo extraído é gravado. | Evita confirmar dado a partir de uma fala ambígua. | Fase 3 |
| D-38 | Etapa cujas transições já são verdadeiras pelo estado é pulada ao entrar (`pular_se_satisfeita`, padrão `true`), avaliando as condições SEM a interpretação do turno. | §7 regra 5 ("nunca perguntar de novo") sem reaproveitar uma resposta dada a outra pergunta. | Fase 3 |
| D-39 | `mensagem` na transição substitui a mensagem da etapa de destino e impede o pulo automático. | Permite voltar a uma etapa com uma mensagem específica (ex.: divergência). | Fase 3 |
| D-40 | Erro ao avaliar uma expressão = falso + registro no rastro do turno. | Erro nunca autoriza avanço. | Fase 3 |
| D-41 | Ações `set` e `calcular` gravam com fonte `externo` sem passar pela matriz. | O fluxo é dono desses campos. | Fase 3 |
| D-42 | Gatilho padrão do núcleo: `pedido_humano` → handoff `pedido_do_cliente` (template opcional `transferindo`); desligável com `usar_gatilhos_padrao: false`. | §12: pedido do cliente é gatilho de transferência. | Fase 3 |
| D-43 | Templates declarados no arquivo do fluxo viram versões em `message_templates`; a publicação recompila com os templates atuais. | Templates editáveis no painel sem perder o versionamento. | Fase 3 |
| D-44 | Até a Fase 4, itens `adaptavel` saem com o texto do template e dúvidas recebem o template `sem_base`. | O núcleo nunca inventa resposta; LLM e base de conhecimento entram nas Fases 4 e 6. | Fase 3 |
| D-45 | O fluxo do tenant é escolhido por `settings.fluxo` (ou o único fluxo cadastrado). | Tenant com mais de um fluxo precisa ser explícito. | Fase 3 |
| D-46 | `GET /conversations/{key}` mascara campos `x-pii` e, por padrão, também os que não declaram a marca. | Mascarar é o padrão seguro (§8.7). | Fase 3 |
| D-47 | Se a primeira fala da conversa é uma dúvida, ela é respondida antes da saudação. | Não ignorar a pergunta do cliente. | Fase 3 |
| D-48 | Provedor OpenAI via **Responses API**, sempre com `store=false`, saída `json_schema` estrita, `prompt_cache_key` e parâmetros filtrados pelo mapa de capacidades (`config/ane.php` → `llm.models`). | §9. O formato da API e as capacidades do `gpt-6.1-terra` **não foram verificados contra a API real** (sem chave no ambiente; Q1). | Fase 4 |
| D-49 | Uma chamada de reparo para JSON inválido do interpretador; depois disso o turno falha (`falha_modelo`) e segue o backoff/handoff da Fase 1. | §4: falha do modelo não avança o fluxo. | Fase 4 |
| D-50 | Só itens `adaptavel` passam pelo LLM (uma chamada por turno). Reprovado pelo validador: regenera uma vez; reprovado de novo ou LLM fora: usa o texto aprovado do template. Só se até o texto aprovado for barrado: template `contingencia` + handoff `falha_validacao`. | O texto do template é a contingência natural e já foi validado na publicação. | Fase 4 |
| D-51 | Templates são validados contra as regras de saída do tenant (termos proibidos, sistemas internos, negar ser IA) na **publicação**. | Templates exatos não passam pelo LLM. | Fase 4 |
| D-52 | Política de identidade: por padrão a Ane nunca nega ser IA (`settings.identidade.pode_negar_ia = false`). | §1 (padrão adotado). | Fase 4 |
| D-53 | Custo por chamada em `llm_calls` (preço vigente em `model_prices`, cadastrado com `ane:llm:price`); custo do turno e da conversa agregados no commit. Sem preço cadastrado, o custo fica nulo (não estimado). | Não inventar preço. | Fase 4 |
| D-54 | Prompts do núcleo em `resources/prompts/*.md`, versionados em `prompt_versions` (nova versão quando o arquivo muda; versão do tenant tem precedência). | §9. | Fase 4 |
| D-55 | Até a Fase 6, dúvidas recebem o template `sem_base` (não há base de conhecimento ainda); a regra de ancoragem do validador entra junto com o RAG. | Nunca inventar resposta. | Fase 4 |
| D-56 | Imagens com **GD + exif** (não Imagick); HEIC via `heif-convert` (libheif); PDF com poppler (`pdfinfo` detecta senha, sem depender de qpdf). | Menos dependências nativas; tudo disponível na imagem Debian. | Fase 5 |
| D-57 | O arquivo guardado é a versão **sem metadados** (JPEG/PNG: EXIF/GPS removidos sem perda; HEIC: convertido para JPEG sem metadados). O hash de deduplicação é o do arquivo recebido. | §8.1 (remover EXIF) + minimização. | Fase 5 |
| D-58 | Qualidade: problema só quando a métrica determinística E o modelo concordam, ou quando a métrica está em nível crítico. Reflexo = blocos saturados e uniformes, medido só quando a imagem não é majoritariamente branca. | Evita falso positivo do modelo e de documentos com fundo branco. Limiares calibrados com imagens sintéticas: revisar com amostras reais. | Fase 5 |
| D-59 | Segunda passada: campos obrigatórios ausentes ou duvidosos; sem obrigatórios declarados, só campos lidos com confiança baixa. | Não pagar para reler campo que não existe no documento. | Fase 5 |
| D-60 | Resultados da mídia entram no turno por "análises ainda não aplicadas" (`media_analyses.applied_at`), marcadas no commit. O turno espera a análise até `ane.media.max_wait_s` (90 s); depois segue e o resultado entra no turno seguinte. | Atomicidade e nenhum resultado perdido. | Fase 5 |
| D-61 | Mensagem "estou analisando" **não implementada** (o prompt diz "pode"). | Fica para quando houver medição real do tempo de análise. | Pendente |
| D-62 | `tipo_inesperado` tem prioridade sobre problemas de qualidade; tipo pedido em outra etapa é "fora de etapa" (guardado conforme `aceita_midia_fora_de_etapa`). | Não pedir "foto melhor" do documento errado. | Fase 5 |
| D-63 | Validade da fatura e idade máxima são do fluxo (`campos_obrigatorios`, `fatura.idade_max_meses` sem padrão). | §0: não inventar regra de negócio. | Fase 5 |
| D-64 | Limites de imagem: 8000 px por lado e 40 MP; `memory_limit` 512M nos containers. | GD descomprime a imagem inteira na memória. | Fase 5 |
| D-65 | Falha repetida da análise (esgotadas 3 tentativas) gera o evento `falha_analise_midia` e o gatilho padrão de handoff `falha_midia`. | §12. | Fase 5 |
| D-66 | Embeddings: `text-embedding-3-small`, 1536 dimensões, configuráveis (`MODEL_EMBEDDINGS`, `ANE_EMBEDDING_DIMENSIONS`). A dimensão vale na migration: trocar de modelo exige migration + reindexação. | Padrão provisório da Q2 (não verificado contra a API real). | Fase 6 |
| D-67 | Ferramentas são chamadas pelo **backend** (o interpretador sinaliza `precisa_conhecimento`), nunca diretamente pelo modelo. | Controle, limite por turno e auditoria; menos superfície para prompt injection. | Fase 6 |
| D-68 | Ciclo do documento: cadastrar (indexa) → aprovar (só versão indexada; aposenta a aprovada anterior) → aposentar. Só versões aprovadas de documentos ativos são consultadas. | §10: documentos aprovados, com versão. | Fase 6 |
| D-69 | Resposta a dúvida com base: o Responder recebe só os trechos acima do limiar e precisa citar as fontes; o validador barra resposta sem fonte ou com fonte não fornecida (ancoragem). Reprovado duas vezes → template `sem_base`. | §10: "sem base suficiente, não inventar". | Fase 6 |
| D-70 | `conhecimento.limiar_similaridade` = 0.45 e `conhecimento.k` = 4 como padrão. | **Calibrar** com o modelo de embeddings real e a base real. | Fase 6 |
| D-71 | Cache das ferramentas no Redis (1 h) com chave que inclui a revisão da base (muda a cada aprovação/aposentadoria). | §10: cache enquanto a versão da base não mudar. | Fase 6 |
| D-72 | Base vazia não gera embedding da consulta. | Custo. | Fase 6 |
| D-73 | `ToolRegistry` é `scoped` (não singleton). | As ferramentas dependem do `TenantContext`; singleton faria um tenant vazar entre jobs do mesmo worker. | Fase 6 |
| D-74 | Painel com **um tenant por vez**, escolhido na URL (`/admin/{slug}`, tenancy do Filament). O middleware `SetPanelTenant` põe o tenant no `TenantContext`, e o escopo global dos models faz o isolamento, como na API. | Mesmo mecanismo de isolamento da API, sem consultas "sem tenant" no painel. | Fase 7 |
| D-75 | Usuários globais com **perfil** (`admin`, `operador`, `leitura`) e acesso por tenant em `tenant_user` (admin enxerga todos). Revelar dados pessoais é uma permissão à parte (`can_reveal_pii`). Admin: configuração (fluxo, parâmetros, templates, base) e usuários. Operador: handoff, edição de estado, reentrega, simulador e dry-run. | §15. | Fase 7 |
| D-76 | Q8 com o padrão: login local + **2FA por app autenticador (TOTP)** com códigos de recuperação, **obrigatório** por padrão (`ANE_PANEL_REQUIRE_MFA`, desligar só em desenvolvimento). Usuários criados com `ane:user:create` ou pelo painel, com senha inicial mostrada uma vez. | Padrão da Q8. SSO pode entrar depois sem mudar os perfis. | Fase 7 |
| D-77 | Dados pessoais no painel: campos `x-pii` (e os sem a marca, D-46) e registros de documentos aparecem **mascarados** (só os 2 últimos caracteres); no texto das mensagens, CPF, CNPJ, e-mail e telefone são mascarados por padrão. Nomes no texto livre continuam visíveis. Revelar exige motivo, gera `reveal_pii` na auditoria e vale só enquanto a página estiver aberta. | §8.7 sem impedir a leitura da conversa. | Fase 7 |
| D-78 | Edição de estado pelo painel: só campos do schema do fluxo, validados pelo `FieldValidator`; fonte `confirmado` ou `externo`, confiança 1.0; `state_events` com origem `painel` e o usuário em `actor`; mudar de etapa limpa a `ultima_pergunta`. Grava com optimistic locking: um turno em execução detecta o conflito e reprocessa com o estado novo. | §15 (edição com auditoria) e P4. | Fase 7 |
| D-79 | **Dry-run** roda contra o estado **atual** da conversa (não existe cópia histórica do estado), com as mensagens, o histórico e as análises de mídia que o turno original viu, a versão de fluxo escolhida e os prompts e parâmetros atuais. O resultado fica num turno `dry_run` (status final `discarded`, `dry_run_of` = original), ignorado pelo orquestrador e pelos sweepers; nada vai para o estado nem para as entregas. As chamadas ao modelo são reais e entram no custo da conversa. | §15. Reconstruir o estado antigo pelos `state_events` fica para quando houver necessidade. | Fase 7 |
| D-80 | **Simulador** no próprio tenant, pelo cliente de API interno `simulador` (sem callback; respostas lidas do banco) e conversas `simulador:<id>`, que aparecem na lista de conversas. A ARCHITECTURE §17 previa um tenant `sandbox`: continua possível (crie o tenant e importe o fluxo nele), mas não é obrigatório. | Testar o fluxo real do tenant sem copiar configuração. | Fase 7 |
| D-81 | Template editado no painel vale **na hora** para as versões publicadas; por isso só é salvo se toda versão publicada afetada continuar válida (variáveis fornecidas, trechos obrigatórios, regras de saída). A publicação passou a conferir as variáveis dos templates **do banco** (o que o turno usa) mesmo quando o YAML declara a mesma chave; antes o YAML prevalecia nessa conferência. | Correção encontrada na Fase 7: um template editado com variável inexistente passaria pela publicação e quebraria o turno. | Fase 7 |
| D-82 | Pré-visualização de anexo por **URL assinada de 5 minutos**, emitida para um usuário, que reconfere o acesso ao tenant, registra `preview_file` e serve a versão sem metadados com `Content-Security-Policy: sandbox`. | §8.7. | Fase 7 |
| D-83 | `audit_logs` próprio (somente inserção; antes/depois criptografados). Visível para admin; antes/depois só para quem pode revelar dados pessoais. | §15 e §8.7. | Fase 7 |
| D-84 | Handoff e resume feitos **no painel** avisam o chamador com `conversation.status_changed` (outbox, mesma transação, ordem por conversa), conforme D-32. | Sem o evento, o sistema chamador não saberia que o bot silenciou. | Fase 7 |
| D-85 | Custos exibidos em USD e BRL com taxa fixa de exibição (`ANE_USD_BRL`, padrão 5,0). Chamadas sem preço cadastrado não somam (D-53). | Valores ficam em micro-USD (D-15). | Fase 7 |
| D-86 | Ficam para depois (plano revisado: painel reduzido): editor de prompts e de regras de saída, painel de custos por período com gráficos, cadastro de tenants e clientes de API pelo painel, exclusão de dados sob pedido (LGPD). Hoje são feitos por comando (`ane:llm:price`, `ane:tenant:create`, `ane:client:create`, `ane:prompts:sync`). | Escopo da Fase 7 no plano revisado. | Pendente |
| D-87 | **Fase 8 (migração do n8n) cancelada:** sem importação de conversas do n8n, relatório do modo sombra nem reprodução de conversas exportadas. O campo `shadow` da API continua existindo (processa sem entregar) para quem quiser usar. | Orientação de 19/11/2026. A Q6 deixa de ser necessária. | **Confirmado** |
| D-88 | Mídia em **S3** pelo disco `media_s3` (bucket privado, SSE `AES256` ou `aws:kms`, endpoint configurável para provedores compatíveis), escolhido com `ANE_MEDIA_DISK`. Cada anexo guarda o próprio disco, então a troca vale para os arquivos novos e os antigos seguem legíveis; `ane:media:move-disk` migra com verificação do conteúdo. O disco local continua o padrão de desenvolvimento. | Encerra D-20. §8.1: bucket privado e criptografado. | Produção |
| D-89 | `/api/health` passa a checar atraso das filas (job pendente mais antigo × `ane.health.queue_lag_s`) e o batimento do scheduler (a cada minuto). Sem detalhes na resposta. | §13. Scheduler parado = sweepers e expurgo parados, sem erro visível. | Produção |
| D-90 | Dados pessoais mascarados em **todos** os canais de log (processador Monolog via `tap`) e no Sentry (`send_default_pii` fixo em `false` + `before_send`). Chaves `id`/`*_id` ficam intactas para a correlação. Sentry só liga com DSN. | §13 e §8.7. | Produção |
| D-91 | Imagem de produção separada (`docker/production`): php-fpm + nginx, sem dependências de dev, opcache sem revalidação, usuário `www-data`, caches gerados ao iniciar; migrations como passo explícito do deploy. `compose.prod.yaml` para um host. | A imagem de desenvolvimento usa `artisan serve` e traz ferramentas de teste. | Produção |
| D-92 | `ane:check-production`: lista de verificação com falhas e avisos, incluindo **gravar, ler e comparar** um arquivo no disco de mídia. | O SeaweedFS 3.97 devolve o objeto ainda cifrado quando gravado com SSE-S3 (verificado nos testes); um provedor assim corromperia a mídia sem erro aparente. | Produção |
| D-93 | Endurecimento da borda: cabeçalhos de segurança em todas as respostas (HSTS em HTTPS), proxies confiáveis por configuração (`ANE_TRUSTED_PROXIES`), Horizon só para admin ativo com 2FA configurado, cookies `Secure` e sessão criptografada em produção. Backup lógico do PostgreSQL com verificação e teste de restauração (`scripts/`). | §14. | Produção |
| D-94 | Suíte `Concurrency` com processos PHP reais (mesmo `message_id` em paralelo, mensagens simultâneas criando a conversa, o mesmo turno em vários workers). Encerra a pendência de D-35. | §14: proteção contra resposta duplicada e mensagens simultâneas. | Produção |

## Perguntas em aberto

Perguntas que alteram regra de negócio ou infraestrutura. Nenhuma bloqueia a Fase 1; cada uma pode ser respondida até a fase indicada.

| ID | Pergunta | Fase | Padrão se não houver resposta |
|---|---|---|---|
| Q1 | O modelo `gpt-6.1-terra` está confirmado? Ele aceita visão, saída estruturada estrita, `reasoning_effort`, `prompt_cache_key` e retenção zero? Qual o preço por Mtok (entrada, cache, saída)? | 4 | Usar o nome configurado e descobrir as capacidades por teste de fumaça; o custo fica "desconhecido" até o preço ser cadastrado. |
| Q2 | Qual modelo de embeddings (e dimensão) usar para a base de conhecimento? | 6 | Adotado provisoriamente: `text-embedding-3-small`, 1536 (D-66). |
| Q5 | Durante o handoff, o chamador consegue enviar as mensagens do atendente humano para o núcleo (para entrarem no histórico)? | 2 | Aceitar `author: atendente` como opcional. |
| Q6 | ~~Formato atual dos dados no n8n/Redis?~~ Descartada: não haverá migração do n8n (D-87). | — | — |
| Q7 | Retenção de 30 dias aprovada pelo jurídico? Por quanto tempo guardar o texto das mensagens e os campos extraídos? | 5 | 30 dias para arquivos; mensagens e campos sem expiração até haver definição. |
| Q8 | Usuários do painel: login local com e-mail e senha + 2FA, ou SSO (Google Workspace, etc.)? | 7 | Login local + 2FA (Filament). **Adotado na Fase 7 (D-76).** |
| Q9 | Há contrato de retenção zero com a OpenAI? | 5 | Assumir que não há e enviar ao modelo o mínimo necessário. |
| Q10 | Volume esperado (conversas e mensagens por dia, pico) e meta de latência por resposta? | 1 | Dimensionamento inicial do §6.1 da arquitetura. |
| Q11 | Callback único por tenant ou por chave de API (vários sistemas chamadores no mesmo tenant)? | 1 | Por `api_client` (cobre os dois casos). |
| Q12 | Tamanhos-limite de mídia: tamanho máximo, páginas e dimensões? | 5 | 50 MB (era 15 MB até 19/12/2026), 10 páginas, 8000 px no maior lado (parâmetros). |
| Q13 | Quando o cliente fornece o dado pedido **e** faz uma dúvida na mesma fala, a etapa avança no mesmo turno? | 4 | Não: grava o dado, responde a dúvida e retoma a etapa; avança no turno seguinte (parâmetro `fluxo.avancar_com_duvida = false`). Ver RESPOSTAS_E_ANALISES §A.4. |

## Plano de fases revisado (proposta)

Com a prioridade de D-22, a fundação fica enxuta e o esforço vai para as Fases 3 a 5:

| Fase | Entrega | Escopo em relação ao original |
|---|---|---|
| 1 | Fundação: Laravel, Podman Compose (app, worker, Postgres, Redis), tenants, chaves de API, ingestão idempotente, turnos e debounce, outbox e callbacks | Sem S3; disco local |
| 2 | Memória: mensagens, estado estruturado, matriz de sobrescrita, auditoria | Igual |
| 3 | Motor de fluxo + fluxo fixture + `MessagePlan` | Igual |
| 4 | **Geração de respostas:** provedor LLM, interpretador, responder, templates, validador de saída, custos | Prioridade |
| 5 | **Análise de mídia:** etapas B.3 a B.14, fatura e identidade, gerador de imagens sintéticas | Prioridade |
| 6 | Conhecimento (RAG) e ferramentas | Igual |
| 7 | Painel: inicialmente só o necessário para operar (conversas, estado, fluxo, parâmetros, templates, simulador) | Reduzido; o resto depois |
| 8 | ~~Migração do n8n, modo sombra~~ (cancelada, D-87). Armazenamento S3 e endurecimento: **feitos** (D-88 a D-94) | — |
