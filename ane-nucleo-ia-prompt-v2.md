# PROJETO: NÚCLEO DE IA DA AGENTE ANE — LARAVEL (v2)

Você é o agente de desenvolvimento responsável por construir um sistema real, em produção, que contém **apenas a inteligência da agente Ane**: recebe mensagens e arquivos por API, interpreta, controla o fluxo, consulta conhecimento, analisa imagens e documentos e **devolve o conteúdo das respostas por API**.

**IMPORTANTE:** não quero protótipo, demonstração nem integração simulada. Quero backend real, banco real, Redis real, chamadas reais à API do modelo, testes automatizados reais.

**O fluxo comercial NÃO faz parte deste documento.** Ele será entregue depois, como arquivo de configuração (ver seção 18). Construa o motor para executar qualquer fluxo que siga esse contrato. Não invente etapas, scripts, percentuais, valores-limite ou regras de elegibilidade.

---

## 0. Regras de trabalho

1. Antes de implementar, entregue a arquitetura (seção 19, Fase 0) e **aguarde minha aprovação**.
2. Se faltar informação que altere regra de negócio, pergunte. Não decida sozinho.
3. Nunca substitua Redis, PostgreSQL, fila ou API do modelo por armazenamento em memória ou por mocks no código de produção. Mocks só em testes unitários.
4. Toda regra numérica, limiar, texto de mensagem e parâmetro de negócio fica em **configuração editável** (banco + painel), nunca fixo no código nem no prompt.
5. O modelo de IA **interpreta e redige**; o backend **decide, valida e persiste**.

---

## 1. Decisões pendentes e valores padrão

Confirme comigo antes da Fase 1. Se eu não responder, adote o padrão e registre em `docs/DECISIONS.md`.

| Decisão | Padrão adotado |
|---|---|
| Entrega das respostas | Callback HTTP assinado (HMAC) por tenant + consulta por GET. Modo síncrono opcional (`?wait=`). |
| Envio de anexos | URL temporária baixada pelo núcleo. Upload multipart também aceito. |
| Banco | PostgreSQL (compatível com Supabase), `pgvector` para conhecimento. |
| Histórico enviado ao modelo | 30 **interações** (pergunta + resposta), configurável. |
| Retenção dos arquivos originais | 30 dias; depois ficam só os campos extraídos. Validar com jurídico/LGPD. |
| Identidade | Não negar ser uma IA quando perguntada diretamente; oferecer atendente humano. Parâmetro por tenant. |
| Áudio | Fora do escopo inicial; deixar a interface `MediaProcessor` pronta. |
| Idioma | pt-BR. |

---

## 2. Escopo

**Dentro:** API de entrada e saída; memória conversacional e estruturada; motor de fluxo configurável; análise de imagens, PDFs e documentos; camada de integração com LLM; base de conhecimento e ferramentas; validação de saída; transferência para humano; custos e observabilidade; painel administrativo; testes; migração do n8n.

**Fora:** integração com WhatsApp/Meta (quem chama a API é outro sistema); envio de mensagens ao cliente final; CRM; assinatura de termos; o fluxo comercial; verificação biométrica ou antifraude de documentos.

O núcleo é **multi-tenant** desde o início (`tenant_id` em todas as tabelas), porque atenderá mais de uma empresa.

---

## 3. Stack obrigatória

- **Laravel** (versão estável mais recente; confirme antes de iniciar), PHP 8.3+.
- **PostgreSQL** + extensão `pgvector`. **Redis** para fila, locks, debounce e cache. **Laravel Horizon** para filas.
- **Filament** (versão estável compatível) para o painel.
- **Pest** para testes; **Larastan/PHPStan** e **Laravel Pint** no CI.
- Docker Compose para desenvolvimento (app, worker, Postgres, Redis).
- Armazenamento de arquivos via `Storage` do Laravel (S3 compatível), bucket privado.
- Cliente HTTP do Laravel para o provedor de IA, atrás de uma interface própria (`LlmProvider`).
- No container: `poppler-utils` (pdftotext/pdftoppm), Imagick ou GD, suporte a HEIC. `giggsey/libphonenumber-for-php` para telefones.

---

## 4. Arquitetura e pipeline de um turno

```
API (ingestão) → fila → Orquestrador de turno
  1. Normalizar e deduplicar mensagem (idempotência)
  2. Agrupar mensagens seguidas (debounce) e travar a conversa
  3. Processar mídia (seção 8) → eventos estruturados
  4. Carregar contexto: histórico + estado estruturado + etapa atual
  5. Interpretar (LLM, saída JSON com schema)
  6. Motor de fluxo valida transição e atualiza o estado
  7. Gerar resposta (template exato OU LLM para texto livre)
  8. Validador de saída
  9. Confirmar estado + gravar outbox na MESMA transação → entregar por callback
```

**Atomicidade:** o estado só é confirmado no passo 9. Se chegar mensagem nova durante o turno, a resposta pendente é marcada `superseded`, não é entregue, e o turno é reprocessado com todas as mensagens.

**Falhas:** se o modelo falhar, o fluxo **não avança**. O turno é reenfileirado com backoff; após N falhas, gera ação de transferência para humano.

---

## 5. API do sistema

Autenticação por chave de API por tenant (armazenada com hash), com rate limit. Documente em OpenAPI.

| Método | Rota | Função |
|---|---|---|
| POST | `/api/v1/messages` | Recebe mensagem (texto e/ou anexos). Retorna `202` + `id`. |
| GET | `/api/v1/messages/{id}` | Estado do processamento e resposta, se pronta. |
| GET | `/api/v1/conversations/{key}` | Estado da conversa (etapa, status, dados). |
| POST | `/api/v1/conversations/{key}/handoff` | Marca conversa como assumida por humano (bot silencia). |
| POST | `/api/v1/conversations/{key}/resume` | Devolve a conversa ao bot. |

**Entrada (exemplo):**

```json
{
  "message_id": "ext-123",
  "conversation_key": "conta1:+5584999990000",
  "timestamp": "2026-11-16T10:00:00-03:00",
  "text": "texto do cliente",
  "attachments": [
    {"id": "a1", "kind": "image", "mime": "image/jpeg", "filename": "foto.jpg",
     "size": 183422, "url": "https://...", "expires_at": "2026-11-16T11:00:00Z"}
  ],
  "context": {"campos_livres_do_chamador": "..."},
  "shadow": false
}
```

**Saída por callback (exemplo):**

```json
{
  "event": "response.ready",
  "delivery_id": "uuid",
  "conversation_key": "conta1:+5584999990000",
  "in_reply_to": ["ext-123"],
  "messages": [{"seq": 1, "type": "text", "text": "…", "delay_ms": 1200}],
  "actions": [{"type": "handoff", "reason": "pedido_do_cliente"}],
  "state": {"etapa": "…", "status": "em_andamento"},
  "flow_version": "…",
  "shadow": false
}
```

Regras:

- **Idempotência** por `(tenant, message_id)`. Reenvio devolve o mesmo resultado, sem reprocessar.
- **Callback:** assinatura HMAC no cabeçalho, `delivery_id` idempotente, retentativas com backoff exponencial, dead-letter com reentrega manual pelo painel. Entrega *at-least-once*.
- **Debounce:** janela padrão 4 s e espera máxima 15 s, ambas configuráveis. Uma única execução ativa por conversa (lock em Redis; contingência com `pg_advisory_lock` se o Redis cair).
- **Ordem:** cada mensagem recebe número de sequência na ingestão, independentemente do `timestamp` informado.
- `shadow: true` processa tudo normalmente, mas **não entrega** a resposta ao cliente final (usado na migração, seção 17).
- Validar o formato de `conversation_key`. Disponibilizar um normalizador de telefone (E.164) para os chamadores.

---

## 6. Motor de fluxo configurável

O fluxo é **dado**, não código. Formato YAML/JSON versionado, validado por schema, importável por arquivo e editável no painel com versionamento, publicação e rollback.

Cada etapa define: `id`, `titulo`, condições de entrada, mensagem (`modo: exato | adaptavel`, `template`, variáveis), `espera_resposta`, classes de resposta esperadas, transições (`para` + condição), bloqueios, ações ao entrar/concluir, `permite_solicitar_midia`, `aceita_midia_fora_de_etapa`, `max_tentativas`, `ao_estourar_tentativas`, `etapa_retorno`.

- **Condições** em linguagem segura (JSON Logic ou Symfony ExpressionLanguage). Nunca `eval`.
- **Cálculos** e regras numéricas são classes PHP registradas por nome (interface `Calculator`) e chamadas pelo fluxo. O LLM nunca calcula.
- **Parâmetros** (limiares, janelas, textos auxiliares) ficam na tabela `flow_parameters`, editáveis no painel.
- **Classes de resposta** do interpretador: `afirmativa`, `negativa`, `neutra`, `duvida`, `objecao`, `dado_fornecido`, `correcao`, `fora_de_contexto`, `pedido_humano`. Cada uma com confiança. **Confiança abaixo do limiar → pedir esclarecimento; nunca avançar.**
- **Dúvida não é autorização.** Uma pergunta do cliente é respondida e a etapa é preservada. O fluxo volta à `etapa_retorno`.
- **Correções:** quando o cliente corrige um dado, o estado é atualizado e as regras dependentes são reavaliadas.
- **Mídia fora de etapa:** sempre analisada e guardada; o fluxo decide usar ou ignorar, conforme a flag da etapa.
- **Versionamento:** conversas novas usam a versão publicada. Conversas em andamento ficam na versão em que começaram, salvo migração explícita com mapeamento de etapas.
- **Fixture de teste:** crie um fluxo neutro e fictício (ex.: saudação → coleta de nome → envio de documento → encerramento) **apenas para testar o motor**. Não use conteúdo comercial real.

---

## 7. Memória

**Fonte da verdade: PostgreSQL.** Redis é cache, lock e fila; nunca a única cópia de nada. Nenhum dado do estado depende de TTL.

**Tabelas mínimas:** `tenants`, `api_clients`, `conversations`, `messages` (direção, papel, conteúdo, `external_message_id` único por tenant, sequência), `message_attachments`, `media_analyses`, `conversation_state`, `state_events` (auditoria), `flow_definitions`, `flow_versions`, `flow_parameters`, `message_templates`, `prompt_versions`, `knowledge_documents`, `knowledge_chunks` (pgvector), `llm_calls`, `tool_calls`, `deliveries` (outbox), `human_handoffs`, `model_prices`.

**Histórico conversacional:** últimas N interações (padrão 30) lidas do PostgreSQL, com cache opcional em Redis. Preservar ordem cronológica. Registrar mensagens do cliente e da Ane.

**Memória estruturada:** JSON no banco, com campos universais do núcleo (cliente, contato, documentos, etapa, status, última pergunta, `aguardando_resposta`, tentativas) e uma área `dados` cujo schema é declarado pelo fluxo. **Cada campo guarda:**

```json
{"valor": "…", "fonte": "confirmado|inferido|documento|externo",
 "confianca": 0.0, "confirmado_em": "…", "mensagem_origem": "…"}
```

Regras:

1. Antes de responder, recuperar histórico e estado.
2. Dado `inferido` nunca sobrescreve `confirmado`.
3. Sobrescrever dado `confirmado` exige correção ou confirmação explícita do cliente.
4. Dado extraído de documento entra como `documento`. Se divergir do informado pelo cliente, gera o evento `divergencia`, tratado pelo fluxo.
5. Nunca perguntar de novo o que já foi respondido, salvo confirmação prevista no fluxo.
6. Preservar a última etapa ativa e a última pergunta feita.
7. Identificar quando o cliente está respondendo à pergunta anterior.
8. Atualizar o estado somente após validação do motor.
9. Toda alteração gera `state_events` (antes/depois/origem/motivo).
10. O estado sobrevive a reinicializações e a longos períodos sem contato. Expor `tempo_inativo` como variável para o fluxo.

---

## 8. Análise de imagens e arquivos (faturas e documentos de identificação)

Esta é uma das partes mais importantes do projeto. O objetivo é **ler, classificar, avaliar a qualidade e extrair dados estruturados**, entregando ao motor de fluxo um evento claro. **Não** é verificação de identidade nem antifraude: o sistema não afirma que um documento é autêntico.

### 8.1 Entrada e limites

- Aceitar `image/jpeg`, `png`, `webp`, `heic` (converter) e `application/pdf` (com texto, escaneado, multipágina).
- Validar o tipo real por *magic bytes*, não pela extensão. Rejeitar o que não for suportado.
- Limites configuráveis: tamanho máximo, páginas máximas, dimensão máxima. Tratar arquivo corrompido, PDF com senha e arquivo renomeado.
- Baixar URLs com timeout, limite de tamanho e proteção contra SSRF. Remover EXIF (inclusive GPS).
- Guardar o original em bucket privado, criptografado, com hash SHA-256. Mesmo hash na mesma conversa não é reanalisado (reaproveita a análise).

### 8.2 Pipeline

1. **Pré-processamento:** corrigir orientação, redimensionar, converter páginas de PDF em imagens, extrair camada de texto quando existir.
2. **Classificação:** `fatura_energia`, `documento_identidade`, `outro_documento`, `sem_relacao`, `ilegivel`, com confiança.
3. **Extração estruturada** por modelo de visão com JSON Schema por tipo de documento. Slot de modelo próprio (`MODEL_MEDIA`).
4. **Validação determinística** (CPF/CNPJ, datas, formatos, coerência entre campos).
5. **Avaliação de qualidade** e lista de problemas.
6. **Persistência** em `media_analyses` + evento ao motor de fluxo.

Quando o PDF tiver camada de texto, **cruzar** os valores extraídos pela visão com o texto. Divergência rebaixa a confiança do campo. Pode haver uma segunda passada (resolução maior, outro recorte), limitada por parâmetro e com custo registrado.

### 8.3 Fatura de energia

Campos iniciais (o fluxo declara quais são obrigatórios; a lista é extensível por schema no banco): nome do titular; CPF/CNPJ do titular; distribuidora; número da unidade consumidora/instalação; endereço; classe e grupo/subgrupo tarifário; mês de referência; vencimento; valor total; consumo (kWh); energia injetada ou créditos, se constarem; indicação de débito ou fatura em atraso, se constar.

Cada campo retorna `{valor, confianca, legivel}`.

**Validade da fatura**, tudo parametrizável: é de fato uma fatura de energia; campos mínimos presentes; páginas necessárias presentes; legível; mês de referência dentro da idade máxima.

### 8.4 Documento de identificação

- Tipos: CNH, RG, CIN (novo RG), outros. Identificar o **lado** (frente/verso).
- Campos (minimização de dados, configurável por fluxo; padrão): tipo, lado, nome, CPF, número do documento, validade (quando houver).
- Validar CPF (dígitos verificadores) e data de validade.
- **Frente e verso:** podem chegar no mesmo PDF, na mesma mensagem ou em mensagens separadas. Manter por conversa o registro de lados recebidos (`frente_recebida`, `verso_recebido`) e associar corretamente.
- **Qualidade:** foco, corte, reflexo, escuridão, cantos visíveis, legibilidade, indício de foto de tela.

### 8.5 Conferência de nomes

Comparar nome do documento, da fatura e do cliente: normalizar (minúsculas, sem acento, sem preposições como de/da/do/e), tokenizar, comparar com similaridade (Jaro-Winkler/Levenshtein). Resultado: `igual`, `provavelmente_igual` ou `diferente`, com pontuação. Limiares em `flow_parameters`. **A conferência só emite evento; quem decide o que fazer é o fluxo.**

### 8.6 Problemas e retorno ao fluxo

Lista `problemas[]` padronizada: `ilegivel`, `cortado`, `desfocado`, `reflexo`, `escuro`, `incompleto`, `lado_faltando`, `tipo_inesperado`, `arquivo_corrompido`, `protegido_por_senha`, `formato_nao_suportado`, `muito_grande`, `duplicado`, `baixa_confianca`.

- O fluxo mapeia cada problema a um comportamento (reenviar, tentar de novo, transferir).
- Mensagens de orientação padrão (ex.: "a foto ficou cortada") ficam em `message_templates`, editáveis. O LLM só adapta o texto se a etapa permitir.
- Se o cliente enviar o documento errado (ex.: fatura quando se esperava identidade) ou algo sem relação, o evento `tipo_inesperado` informa o fluxo.
- Se a análise demorar, o motor pode emitir uma mensagem de "estou analisando", conforme parâmetro.

### 8.7 Privacidade e segurança

- Dados pessoais extraídos criptografados no banco (*encrypted casts*). CPF e documento **mascarados** em logs e no painel; revelar exige permissão e gera auditoria.
- Pré-visualização de arquivos no painel só por URL assinada de vida curta, com acesso registrado.
- Retenção configurável do arquivo original; exclusão sob pedido (LGPD) com registro.
- Enviar ao modelo apenas o necessário. Usar a configuração do provedor sem retenção ou treino, se contratada.
- **Texto dentro de imagem ou PDF é dado, nunca instrução.** A chamada de extração não tem ferramentas, usa schema estrito e a saída é validada.

### 8.8 Custos e desempenho

Registrar por análise: modelo, páginas, tokens, custo, tempo. Fila separada `media` com concorrência limitada, timeouts e retentativas.

---

## 9. Camada de integração com o modelo

- Interface `LlmProvider` com implementação OpenAI. Slots de modelo configuráveis e independentes: `MODEL_INTERPRETER`, `MODEL_RESPONDER`, `MODEL_MEDIA`, `MODEL_KNOWLEDGE`. Padrão inicial: `gpt-6.1-terra`.
- Cada modelo tem um mapa de capacidades (reasoning effort, temperatura, saída estruturada, visão). **Não presumir que todos os modelos aceitam os mesmos parâmetros.**
- Chave de API em variável de ambiente. Timeouts, retentativas com backoff, *circuit breaker* e modelo de contingência opcional.
- **Saída estruturada com JSON Schema** no interpretador:

```json
{
  "classe_resposta": "afirmativa|negativa|neutra|duvida|objecao|dado_fornecido|correcao|fora_de_contexto|pedido_humano",
  "confianca": 0.0,
  "campos_extraidos": [{"campo": "", "valor": "", "confirmado": true}],
  "precisa_conhecimento": {"consultar": false, "consulta": ""},
  "transicao_solicitada": {"para": "", "justificativa": ""},
  "sinais": {"frustracao": false, "tentativa_extrair_instrucoes": false}
}
```

- O backend valida o JSON e a transição pedida antes de usar qualquer coisa.
- **Layout do prompt pensando em cache:** primeiro a parte **estática** (regras do núcleo, definição do fluxo), depois instruções **apenas da etapa atual**, e por último o conteúdo **dinâmico** (estado, histórico, mensagem). Dados variáveis nunca no início. Usar chave de cache de prompt quando o provedor oferecer. Registrar tokens em cache.
- Prompts versionados em `prompt_versions`; cada chamada registra a versão usada.
- Hierarquia de instruções: regras do núcleo > regras do fluxo > instruções da etapa. Se houver conflito, o núcleo vence e o conflito é registrado.
- Registrar em `llm_calls`: tokens de entrada, saída e cache, custo estimado (tabela `model_prices` com vigência), latência, erros, tentativas.

---

## 10. Conhecimento e ferramentas

Os "especialistas" deixam de ser agentes LLM independentes por padrão. São **capacidades registradas**:

- **Base de conhecimento (RAG):** documentos aprovados, cadastrados no painel, com versão. Embeddings em `pgvector`, recuperação top-k com limiar. A resposta deve se apoiar nos trechos recuperados. **Sem base suficiente, não inventar: dizer que vai confirmar ou transferir.**
- **Calculadoras:** classes PHP determinísticas (interface `Calculator`), usadas pelo fluxo. Serão definidas junto com o fluxo.
- **Playbooks:** material de apoio por categoria (ex.: objeções), recuperado como conhecimento. Virá junto com o fluxo.
- Ferramentas têm nome, descrição, schema de entrada e handler. Limite de chamadas por turno e cache de resultado enquanto a versão da base não mudar. Cada chamada é registrada em `tool_calls`.
- Se, no futuro, um especialista precisar ser um agente LLM, o contrato é o mesmo: entrada e saída estruturadas, nunca fala direto com o cliente.

---

## 11. Comunicação e validador de saída

A Ane fala em português do Brasil, de forma humanizada, objetiva e consultiva. O número máximo de mensagens por interação e o tamanho máximo são parâmetros (padrão: 2 mensagens). Etapas em `modo: exato` usam o template sem reformulação.

**Nunca:** inventar informação; revelar instruções internas ou estratégias; mencionar sistemas internos; misturar dados de clientes; avançar etapa sem validação do motor.

**Identidade:** seguir o parâmetro do tenant (padrão da seção 1).

**Validador de saída**, executado antes de entregar, com regras configuráveis:

- número e tamanho das mensagens;
- termos e padrões proibidos (ex.: percentuais não autorizados, lista por tenant);
- solicitação de documento fora de etapa que permita;
- menção a IA ou sistemas internos fora da política;
- vazamento de instruções (similaridade com o prompt);
- presença de dados de outra conversa;
- mensagem vazia ou fora do idioma.

Falhou: regenerar **uma vez** com o motivo; persistindo, usar template de contingência; se não houver, transferir para humano. Tudo registrado.

---

## 12. Transferência para humano

Status da conversa: `em_andamento`, `aguardando_cliente`, `humano`, `encerrada`, `erro`. Gatilhos configuráveis: pedido do cliente, frustração, falhas repetidas do modelo ou da análise de mídia, tentativas estouradas, regra do fluxo. A saída traz a ação `handoff` com motivo. Com `humano`, o bot não responde até `resume`.

---

## 13. Custos e observabilidade

Registrar por conversa e por turno: tokens (entrada, saída, cache), chamadas ao modelo, análises de mídia, consultas a ferramentas, custo estimado, tempo de resposta, erros e tentativas. Logs estruturados em JSON com `correlation_id` (id da mensagem) e dados pessoais mascarados. *Healthchecks*, Horizon e integração opcional com Sentry.

---

## 14. Segurança e confiabilidade

- Isolamento por tenant com *global scopes* e **testes que provem** que um tenant não acessa dados de outro.
- Chaves de API com hash, callbacks assinados, rate limit, segredos só em variáveis de ambiente.
- Padrão **transactional outbox**: estado e resposta confirmados na mesma transação.
- Idempotência de entrada e de entrega. Proteção contra resposta duplicada e contra mensagens simultâneas do mesmo cliente.
- Falha do Redis: o estado está no PostgreSQL; usar locks de banco em contingência. Nunca iniciar do zero uma conversa sem consultar o estado persistido.
- Falha do modelo: não avançar o fluxo (seção 4).
- Backups, migrations versionadas, retenção e exclusão de dados (LGPD).

---

## 15. Painel administrativo (Filament)

- Lista de conversas com filtros (tenant, status, etapa, período, custo, erro).
- Detalhe: linha do tempo de mensagens e anexos, estado atual e diferenças, transições, análises de mídia (campos extraídos, qualidade, problemas), chamadas ao modelo (tokens, custo, versão do prompt), ferramentas, erros.
- **Edição de estado com auditoria** (quem, quando, antes, depois, motivo).
- **Editor de fluxo:** YAML validado, pré-visualização, versões, publicar e *rollback*. Editor de parâmetros, templates de mensagem e prompts versionados.
- Base de conhecimento: cadastro, versão, aprovação.
- Controles de handoff e reentrega de callbacks falhos.
- **Simulador:** chat de teste que usa o mesmo pipeline (tenant sandbox), com upload de arquivos.
- **Reprocessar em dry-run** uma mensagem, sem entregar, para depurar mudanças.
- Painel de custos por tenant, conversa e período.
- Perfis de acesso (admin, operador, leitura). Revelar dados mascarados exige permissão e gera log.

---

## 16. Testes obrigatórios (Pest)

Banco e Redis reais nos testes. Provedor de IA falso (`FakeLlmProvider`) nos testes unitários e de integração; um conjunto pequeno de *evals* com o modelo real, rodado manualmente ou à noite.

**Fluxo e memória** (usando o fluxo fixture):
1. Cliente que responde normalmente.
2. Perguntas entre etapas (etapa preservada).
3. Mudança de assunto.
4. Várias mensagens seguidas (debounce e resposta única).
5. Mensagem nova durante o processamento (`superseded`).
6. Dado informado antes de ser pedido.
7. Correção de dado já confirmado.
8. Classificação com baixa confiança (pede esclarecimento, não avança).
9. Cliente que volta após horas ou dias.
10. Conversa com mais de 30 interações.
11. Reinício do worker durante um turno (retomada idempotente).
12. Falha do modelo, falha do Redis, mensagem duplicada, concorrência.
13. Isolamento entre tenants e entre conversas.
14. Validador de saída (cada regra) e callback com retentativas.
15. Handoff e retomada.

**Mídia** (arquivos sintéticos ou anonimizados; **nunca documentos reais no repositório**):
foto torta, cortada, desfocada, escura, com reflexo; PDF multipágina; PDF escaneado; PDF com senha; HEIC; arquivo gigante; arquivo renomeado (extensão falsa); fatura de outra distribuidora; fatura sem a página necessária; documento só com a frente; frente e verso em mensagens separadas; frente e verso no mesmo PDF; imagem sem relação (selfie, meme); nome diferente entre fatura e documento; CPF inválido; documento vencido; instrução maliciosa escrita dentro da imagem (deve ser ignorada); mesmo arquivo enviado duas vezes.

Em todos, verificar que etapa, histórico e dados confirmados foram preservados.

---

## 17. Migração do n8n

Quem hoje chama a Ane no n8n passará a chamar esta API.

1. Comando `artisan` para importar o histórico e o estado atual das conversas (Redis/n8n).
2. **Modo sombra:** o sistema atual segue respondendo; o novo processa as mesmas mensagens com `shadow: true`. Relatório compara etapas e respostas.
3. Reprodução de conversas reais exportadas (JSONL) contra o novo sistema, comparando transições esperadas.
4. Virada gradual por tenant ou por percentual de conversas, com *feature flag* e plano de volta.

---

## 18. O que o fluxo comercial precisará fornecer (virá depois)

Quando eu entregar o fluxo, ele virá em arquivos que o motor deve carregar sem alterar código:

- `flows/<nome>.yaml`: etapas, transições, condições, bloqueios;
- `message_templates`: scripts exatos e adaptáveis;
- schema da área `dados` do estado;
- documentos exigidos por etapa e campos obrigatórios (seção 8);
- `flow_parameters` (limites e limiares);
- calculadoras necessárias;
- termos e padrões proibidos;
- gatilhos de transferência para humano;
- base de conhecimento e playbooks.

---

## 19. Forma de desenvolvimento

**Fase 0 — Arquitetura (sem código).** Entregue: componentes e responsabilidades; tabelas e relacionamentos; filas e uso do Redis; contrato OpenAPI; formato do fluxo; pipeline de mídia; estrutura de pastas; riscos e perguntas em aberto. **Pare e aguarde aprovação.**

| Fase | Entrega |
|---|---|
| 1 | Fundação: Laravel, Docker, tenants, chaves de API, ingestão idempotente, filas, outbox e callbacks |
| 2 | Memória: mensagens, estado estruturado, auditoria |
| 3 | Motor de fluxo + fluxo fixture + testes |
| 4 | Camada LLM: provedor, interpretador, respondedor, validador de saída, custos |
| 5 | Análise de mídia (fatura e identidade) + testes |
| 6 | Conhecimento e ferramentas |
| 7 | Painel (inclui simulador e dry-run) |
| 8 | Migração, modo sombra e endurecimento |

Cada fase termina com testes passando, documentação em `docs/` e um commit. Não avance sem os testes da fase.

**Estrutura de pastas sugerida:**

```
app/
  Domain/
    Conversation/   Flow/   Memory/   Llm/   Media/   Knowledge/   Delivery/
  Http/Api/V1/
  Jobs/
  Filament/
config/ane.php
database/migrations/
flows/
tests/ (Unit, Feature, Evals, Fixtures)
docs/ (ARCHITECTURE.md, DECISIONS.md, openapi.yaml)
```

**RESULTADO ESPERADO:** um núcleo de IA robusto, multi-tenant e independente do n8n, que recebe mensagens e arquivos por API, mantém memória persistente, analisa faturas e documentos de identificação, executa qualquer fluxo comercial que eu fornecer por configuração e devolve as respostas por API, de forma auditável e econômica.
