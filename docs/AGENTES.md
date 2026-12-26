# Plataforma de agentes — Arquitetura

> Status: **aprovada em 16/12/2026**; implementação em andamento no branch `plataforma-agentes`.
> Substitui o motor de fluxo YAML (FLUXO.md), o Interpretador/Responder fixos e o painel Filament.
> Decisões tomadas com o usuário em 16/12/2026 estão na seção 12.

## 1. Ideia geral

Hoje cada turno passa por um pipeline fixo: Interpretador → FlowEngine (YAML) → Responder → Validador.
Na nova versão, **o usuário monta o pipeline**: um grafo visual de nós (agentes de IA, condições, mídia,
base de conhecimento, validação), no estilo do n8n, onde os agentes conversam entre si,
compartilham o contexto e passam a vez até chegar à **mensagem final** que vai para o cliente.

```
 Mensagem do cliente
        │
        ▼
 ┌─────────────┐   etapa=triagem    ┌──────────────┐  passa a vez   ┌───────────────┐
 │ Recepção    │ ─────────────────► │ Qualificação │ ─────────────► │ Especialista  │
 │ (modelo     │                    │ (modelo      │  + resumo,     │ de propostas  │
 │  barato)    │ ◄── consulta ───── │  médio)      │  etapa, dados  │ (modelo forte)│
 └─────────────┘                    └──────────────┘                └───────┬───────┘
        │ dúvida                                                            │
        ▼                                                                   ▼
 ┌─────────────┐                                                  ┌───────────────────┐
 │ Base de     │                                                  │ Validador de saída│
 │ conhecimento│                                                  └─────────┬─────────┘
 └─────────────┘                                                            ▼
                                                                   ┌───────────────────┐
                                                                   │ Resposta final    │ → outbox / callback
                                                                   └───────────────────┘
```

Tudo é configurável pelo usuário do sistema: quantos agentes, que modelo e provedor cada um usa,
o que cada um faz, como se conectam, quais etapas o cliente percorre e quais ferramentas cada agente tem.

## 2. O que fica, o que sai

| Fica (sem mudança de contrato) | Sai |
|---|---|
| API v1, ingestão idempotente, debounce, turnos, lock, `superseded`, commit atômico, outbox, callbacks HMAC, sweepers | Motor de fluxo YAML (`app/Domain/Flow`), comandos `ane:flow:*`, `resources/schemas/flow.v1.json` |
| Pipeline de mídia (download seguro, classificação, extração, validação) | Interpretador e Responder fixos (viram agentes configuráveis) |
| Base de conhecimento (pgvector) e `ToolRegistry` | Painel Filament (substituído pelo novo painel React) |
| Custos (`llm_calls`, `model_prices`, `CostMeter`), disjuntor, mascaramento de dados pessoais, auditoria | Conversas em andamento no fluxo YAML ficam só como histórico |
| Estado estruturado com auditoria (`state_events`) | |

## 3. Conceitos

| Conceito | O que é |
|---|---|
| **Conexão de provedor** | Credencial cifrada por tenant: OpenAI, Anthropic, OpenRouter ou **compatível com OpenAI** (URL base + chave: OpenCode, Ollama, LM Studio, vLLM etc.). Lista os modelos disponíveis e guarda preço por modelo. |
| **Agente** | Nome, avatar (forma e cor), papel, **instruções** (texto livre do usuário), prompt (gerado ou escrito à mão), conexão + modelo, parâmetros (esforço de raciocínio, temperatura quando suportada, máximo de tokens, exibir raciocínio), ferramentas, modelo de contingência. Versionado. |
| **Fluxo (grafo)** | Nós + conexões + **etapas do cliente** + schema dos dados do cliente + parâmetros. Rascunho com salvamento automático; publicação cria uma versão imutável. |
| **Etapa do cliente** | Lista definida no fluxo (nome, descrição, critério, cor, ordem). Todo agente devolve obrigatoriamente a etapa atual e o motivo. Mudanças ficam registradas. |
| **Contexto compartilhado** | "Quadro" da conversa lido e escrito pelos agentes: mensagens, etapa, dados do cliente, notas de cada agente, resumos de passagem, agente responsável atual. Persiste entre turnos. |
| **Execução** | Uma execução do grafo para um turno (equivale ao turno atual). Guarda cada passo, entrada/saída, raciocínio, ferramentas, custo e duração. Visível ao vivo e depois. |

## 4. Tipos de nó

| Nó | Função |
|---|---|
| **Gatilho: mensagem recebida** | Início. Entrega mensagens do turno, anexos e o contexto compartilhado. Opção: retomar no agente responsável do turno anterior. |
| **Agente** | Chama o modelo com o prompt do agente, o contexto e as ferramentas. Saída estruturada (seção 6). |
| **Condição / roteador** | Desvia por etapa, por campo dos dados, por intenção ou por expressão. Várias saídas. |
| **Análise de mídia** | Roda o pipeline de mídia existente sobre os anexos do turno e coloca o resultado no contexto. |
| **Base de conhecimento** | Busca top-k com limiar e coloca os trechos no contexto (também existe como ferramenta). |
| **Transformar** | Define campos, monta textos por expressão, sem LLM. |
| **Validador de saída** | Regras configuráveis (as atuais), com reescrita pelo agente de origem ou desvio. |
| **Resposta final** | Única saída para o cliente: grava as mensagens no outbox na transação do turno. |

## 5. Comunicação entre agentes

Três formas, todas desenhadas no canvas e restritas às conexões existentes:

1. **Passar a vez (transferência entre agentes):** o agente devolve `transferir_para` com um resumo, a etapa e o que espera do próximo. O próximo agente vira o **responsável** e conduz; no turno seguinte a execução pode começar direto nele.
2. **Consultar (agente como ferramenta):** o agente chama outro agente conectado com uma pergunta, recebe a resposta e continua. Ex.: o condutor consulta um "analista de crédito".
3. **Sequência:** a saída de um nó segue para o próximo pela conexão (pipeline).

Todas as trocas viram mensagens no **chat entre agentes** da execução, como uma conversa em grupo.

Proteções: limite de passos e de passagens por turno, limite de custo por turno, detecção de ciclo
(A→B→A sem progresso), tempo máximo do turno. Ao estourar: saída **Erro** do nó, ligada pelo usuário a um **agente de contingência** (outro agente de IA, por exemplo um modelo mais forte que resolve o impasse) ou a uma resposta padrão. Sem ligação, a execução termina como falha, sem resposta ao cliente, e aparece em destaque na tela de Execuções.

## 6. Contrato de saída de um agente

Saída estruturada (JSON Schema estrito, montado pelo sistema a partir do fluxo):

```json
{
  "etapa": "qualificacao",               // enum das etapas do fluxo
  "motivo_etapa": "cliente informou o consumo médio",
  "acao": "responder | transferir | consultar | concluir",
  "transferir_para": "especialista_propostas",   // enum dos agentes conectados
  "resumo_para_proximo": "...",
  "mensagens": ["texto para o cliente"],          // rascunho; só sai pelo nó Resposta final
  "dados": { "consumo_kwh": 420 },                // validados pelo schema do fluxo
  "notas": "observações para os outros agentes",
  "confianca": 0.86
}
```

O que continua decidido pelo backend (princípio P1 adaptado): a etapa só pode ser uma das cadastradas,
o destino só pode ser um agente conectado, os dados passam pela validação e pela matriz de sobrescrita,
e só o nó **Resposta final** grava no outbox.

## 7. Prompt gerado a partir de instruções

1. O usuário escreve instruções curtas ("Recebe o cliente, descobre se é residencial ou empresa, passa para Qualificação").
2. Um **modelo gerador** (escolhido nas configurações) monta o prompt completo usando: instruções, papel, etapas do fluxo, agentes vizinhos e o que cada um faz, ferramentas, regras de saída e tom da empresa.
3. O usuário revisa, edita e publica. Cada versão fica com diff, autor e data.
4. Quando o grafo muda (novo vizinho, nova etapa), o agente é marcado como "prompt desatualizado" e o painel oferece regenerar.

Também é possível escrever o prompt inteiro à mão (modo manual).

## 8. Provedores

Interface única: geração com streaming, ferramentas, saída estruturada, visão, raciocínio resumido, cache de prompt, custo.

| Provedor | Implementação | Observação |
|---|---|---|
| OpenAI | Responses API (já existe; passa a ter streaming e ferramentas) | Resumo de raciocínio quando o modelo oferece |
| Anthropic | SDK oficial em PHP | Raciocínio adaptativo com resumo (`display: summarized`), esforço por agente, cache de prompt, fallback em recusa |
| OpenRouter | API compatível com OpenAI | Acesso a vários modelos com uma chave |
| Compatível com OpenAI | URL base + chave + modelo | OpenCode (Zen/gateway), Ollama, LM Studio, vLLM. Se for usado o servidor local do OpenCode (API própria), um adaptador dedicado é verificado na fase B |

As capacidades de cada modelo (ferramentas, visão, raciocínio, saída estruturada) são descobertas na
lista de modelos do provedor quando disponível, ou cadastradas; parâmetros não suportados nunca são enviados.

## 9. Execuções, histórico e visualização

- **Ao vivo:** Laravel Reverb (WebSocket). Cada passo emite eventos (`node.started`, `thinking.delta`, `message.delta`, `tool.called`, `agent.transfer`, `agent.mention`, `node.finished`) num canal privado por tenant/execução. O canvas acende os nós e anima as conexões; o chat entre agentes aparece em streaming.
- **Gravado:** `executions`, `execution_steps` (entrada, saída, raciocínio resumido, tokens, custo, duração, erro), `execution_events` (linha do tempo). Reabrir uma execução reproduz tudo.
- **Histórico de alterações:** cada salvamento do rascunho gera uma revisão (autor, diff do grafo); publicações e rollbacks auditados. Execução aponta para a versão exata do fluxo e dos agentes.
- **Ações:** reexecutar (dry-run) com a versão atual, copiar dados de uma execução para o editor (testar um nó isolado), avaliação (👍/👎) e etiquetas, como no n8n.

## 10. Novo painel (Inertia + React)

Stack: Inertia 2 + React + TypeScript + Tailwind 4 + React Flow (`@xyflow/react`), componentes acessíveis (Radix).
Autenticação: Fortify com 2FA (TOTP + códigos de recuperação), mantendo perfis (admin, operador, leitura) e revelação auditada de dados pessoais.

Linguagem visual (referências: Grok Bot, temas claro e escuro): fundo arejado, cantos bem arredondados, sombras suaves,
avatares de agente em formas coloridas com "rostinho", tipografia limpa, layout em três colunas
(lista | conteúdo | detalhes), agentes favoritos com avatar grande no topo da lista, e o chat entre agentes
com bolhas agrupadas, separadores de horário e menções (`@Qualificação passou para @Propostas`). O canvas usa fundo claro pontilhado, nós como cartões com o avatar do agente,
conexões curvas, verde para sucesso, vermelho para falha.

| Tela | Conteúdo |
|---|---|
| **Agentes** | Lista com avatares e última atividade; editor (instruções, prompt e versões, modelo, ferramentas, teste rápido em chat) |
| **Fluxos** | Canvas editável, etapas, dados do cliente, parâmetros, revisões, publicar/rollback |
| **Execuções** | Lista com atualização automática e filtros à esquerda; canvas da execução no centro; à direita o **chat entre agentes** com raciocínio recolhível, ferramentas e custos |
| **Conversas** | Clientes, linha do tempo, etapa atual, agente responsável, dados (mascarados), mídia, entregas |
| **Simulador** | Conversa de teste com a execução ao vivo ao lado |
| **Base de conhecimento**, **Provedores e modelos**, **Usuários**, **Auditoria**, **Custos** | Migração das telas atuais |

## 11. Fases

Andamento: **A a G concluídas** (16/12/2026).

| Fase | Entrega |
|---|---|
| **A** | Fundação do painel: Inertia + React + TS, design system (cores, avatares, componentes), autenticação com 2FA e perfis, Reverb. Filament continua no ar até a fase F. |
| **B** | Provedores: interface com streaming e ferramentas; OpenAI, Anthropic, OpenRouter, compatível com OpenAI; conexões cifradas por tenant; catálogo de modelos e preços; tela Provedores e modelos. |
| **C** | Agentes: modelo de dados, versões, geração de prompt com IA, teste rápido em chat; tela Agentes. |
| **D** | Motor de grafo: fluxo e versões, tipos de nó, contexto compartilhado, etapas, contrato de saída, passagem de vez/consulta entre agentes, ferramentas, proteções; liga no `TurnOrchestrator` no lugar do `TurnHandler` atual; remove o motor YAML. |
| **E** | Editor visual do fluxo, revisões, tela de Execuções ao vivo e gravadas, chat entre agentes, reexecução. |
| **F** | Migração do restante do painel (conversas, simulador, base, usuários, auditoria, custos) e remoção do Filament. |
| **G** | Testes ponta a ponta (fluxo com vários agentes e provedores falsos), documentação, ajustes de produção (Reverb no compose, health). |

Cada fase termina com testes (Pest), PHPStan nível 8 e Pint passando, como hoje.

## 12. Decisões (16/12/2026)

| ID | Decisão |
|---|---|
| D-95 | O grafo de agentes **substitui** o motor YAML; etapas passam a ser definidas no fluxo e classificadas pelos agentes. |
| D-96 | Novo painel em **Inertia + React + React Flow** no mesmo repositório; **todo** o painel Filament é migrado e removido. |
| D-97 | Provedores: OpenAI, Anthropic, OpenRouter e compatível com OpenAI (cobre OpenCode e serviços locais); modelo e provedor escolhidos por agente. |
| D-98 | Comunicação: grafo desenhado pelo usuário com passagem de vez livre entre agentes conectados, consulta de agente como ferramenta e contexto compartilhado. |
| D-99 | Prompt gerado por IA a partir das instruções, revisado e versionado; modo manual disponível. |
| D-100 | Execuções visíveis **ao vivo** (Reverb) e gravadas. |
| D-101 | Etapas: lista por fluxo + classificação obrigatória na saída de todo agente. |
| D-102 | RAG, dados do cliente e consulta a outros agentes são **ferramentas**; mídia, validador, condição e transformação são **nós**. |
| D-103 | Sem conversão do YAML: começa limpo; conversas antigas ficam como histórico. |
| D-104 | **Sem atendimento humano.** A plataforma é só de agentes de IA: sai o nó e a ferramenta de handoff humano, a ação `handoff_humano`, as telas de handoff/resume e o handoff automático por falhas do modelo. Impasses e erros vão para um agente de contingência (IA) ou terminam como falha visível. Os endpoints de handoff/resume da API v1 são removidos com o restante (o chamador deixa de recebê-los). |
| D-106 | Novo painel em `/painel/{tenant}` com login próprio (`/entrar`). O 2FA usa as **mesmas colunas e formatos** do Filament (segredo cifrado, códigos de recuperação com hash), então o mesmo usuário entra nos dois painéis até a fase F; código TOTP não pode ser reutilizado. Histórico do navegador cifrado pelo Inertia (dados pessoais não ficam legíveis depois de sair). |
| D-107 | Provedores (fase B): conexões por tenant com chave cifrada (nunca volta ao navegador; mascarada na tela), catálogo sincronizado sem apagar modelos (ficam "fora do catálogo") e sem sobrescrever os editados no painel. Só modelos **habilitados** podem ser escolhidos pelos agentes. Custo: preço do modelo no catálogo; sem preço, o custo informado pelo provedor (OpenRouter); senão desconhecido. A OpenAI não informa capacidades nem preços: são estimados pelo nome e ajustáveis; para a Anthropic os preços dos modelos atuais vêm pré-preenchidos. O endereço da API é livre (inclui `localhost`, para Ollama/LM Studio), por isso a tela é só de admin. |
| D-108 | Streaming em todos os provedores, com raciocínio resumido quando o agente o exibe. O estado de raciocínio do provedor (`raw`) é devolvido intacto no laço de ferramentas do mesmo turno e **não** é persistido entre turnos. |
| D-109 | Agentes (fase C): a linha do agente é o **rascunho**; publicar grava uma versão imutável com a configuração completa, e as execuções usam só a versão publicada. Restaurar copia uma versão para o rascunho. Arquivar libera o identificador (`@chave`). O prompt gerado recebe os outros agentes e as ferramentas como contexto, mas não o contrato de saída (acrescentado na execução). O modelo gerador é escolhido na tela e lembrado por tenant. O teste rápido usa o rascunho, sem ferramentas nem fluxo, e o custo entra em `llm_calls` como `teste_agente`. Conexão com modelos usados por agentes (inclusive em versões) não pode ser removida. |
| D-105 | Visual no estilo do Grok Bot: tema claro **e escuro**, agentes favoritos com avatar grande no topo da lista, chat entre agentes com menções (`@Agente`) e mensagens agrupadas. |
| D-114 | Editor de fluxo (fase E): o rascunho é salvo sozinho a cada mudança (debounce), e o validador roda no servidor a cada salvamento, marcando os nós com problema; publicar exige zero problemas. Conexões: saída (direita) e saída de erro (vermelha) para o fluxo; nos agentes, alça azul = passar a vez, roxa = consultar. Um agente aparece em um só nó. Versões abrem só para leitura e podem ser restauradas no rascunho. Tela Execuções: lista ao vivo pelo canal do tenant; detalhe em forma de chat (raciocínio, ferramentas, `@consulta`, passagens de vez, etapa) com o caminho percorrido no grafo e o contexto de cada passo; reexecução em teste (dry-run) com a mesma versão ou a publicada atual (perfis admin e operador). Sem Reverb, as telas funcionam com o que foi gravado. |
| D-115 | Painel (fase F): o Filament e o Livewire saem; `/admin` redireciona para `/painel`. Telas novas: Conversas (lista com filtros e detalhe com linha do tempo, estado, turnos com dry-run, mídia, chamadas ao modelo e ferramentas, entregas, alterações do estado), Entregas (detalhe e reentrega com motivo), Base de conhecimento, Simulador, Usuários e Auditoria (só admin) e Custos (7/30/90 dias, por dia, finalidade e modelo). Revelar dados pessoais exige permissão e motivo, fica na auditoria e vale **15 minutos** por conversa (sessão); "ocultar" encerra antes. O simulador guarda a chave da conversa na sessão por tenant e atualiza pelo canal do tenant (sem Reverb, consulta a cada 2 s enquanto espera). A senha inicial de usuário novo aparece uma vez na tela. Os segredos de 2FA ficam nas mesmas colunas, agora lidas pelo próprio `User`. |
| D-116 | Produção (fase G): serviço `reverb` no `compose.prod.yaml`, com o nginx encaminhando só o WebSocket (`/app`) na mesma origem do painel; a API HTTP do Reverb fica interna. A configuração de tempo real vai ao navegador em tempo de execução (props `realtime`, só para usuário logado), então a imagem não depende do domínio; `ANE_REVERB_PUBLIC_*` só quando o Reverb fica em outro endereço. O painel React é compilado no estágio `assets` do Dockerfile. Reverb fora não afeta turnos: timeouts curtos no cliente e a execução para de transmitir na primeira falha; no health, `tempo_real` é informativo. `ane:check-production` avisa o que falta, por tenant, para responder (provedor, agente publicado, fluxo ativo). |
| D-117 | Chave do servidor: uma conexão de OpenAI, Anthropic ou OpenRouter pode usar a chave do `.env` (`OPENAI_API_KEY`, `ANTHROPIC_API_KEY`, `OPENROUTER_API_KEY`, via `config('ane.provider_keys')`) em vez de guardar a própria; a chave não vai para o banco e trocar no `.env` vale na hora. Vale para todos os tenants do servidor (a tela é só de admin). `ane:provider:connect <tenant> <tipo>` cria a conexão assim pelo terminal (produção). A Anthropic é cobrada pela conta do Claude Console (uso de API não sai de um plano do claude.ai; os planos Max, Ultra e Team incluem créditos mensais de API que podem ser vinculados a uma organização do Console). |
| D-110 | Motor (fase D): todo turno usa a **última versão publicada do fluxo ativo** (um ativo por tenant); o dry-run usa a versão escolhida. Consulta a outro agente só pela ferramenta `consultar_agente` (o consultado responde em texto, sem ferramentas nem passagem de vez); passagem de vez pela ação `transferir` com resumo, e o turno seguinte retoma no agente responsável quando o gatilho tem `retomar_responsavel`. Contexto compartilhado no estado: etapa, motivo, responsável, notas (últimas 20) e resumo da passagem. |
| D-111 | Falhas: saída fora do contrato ganha `agente.tentativas_formato` novas tentativas; persistindo (ou falha do modelo e da contingência), o turno é reagendado com backoff e, após `turno.max_falhas`, **desiste sem resposta** (mensagens ficam `no_reply`). A saída `erro` de um nó é seguida uma vez por turno (agente de contingência ou resposta padrão). Ciclo de passagens, limites de passos, passagens, custo e tempo encerram a execução como falha visível, sem resposta e sem reprocessar. |
| D-112 | A configuração de documentos da análise de mídia fica no nó **Mídia** (`data.documentos`); o nó aplica aos dados os campos lidos (fonte `documento`, via `data.mapa`), e os agentes veem só o resumo do que foi lido. Os parâmetros (`config/ane.php` → `parameters`) podem ser sobrescritos por fluxo (`params`). |
| D-113 | API v1: saem `POST /conversations/{key}/handoff` e `/resume` e o status `humano`; `flow_version` passa a ser o rótulo da versão do fluxo (`Nome vN`) e a resposta ganha `agente_responsavel`. O validador de saída perde as regras de ancoragem/trechos obrigatórios (eram do Responder); a regra `pedido_midia` vale só quando o fluxo tem nó Mídia. |

## 13. Riscos

| Risco | Mitigação |
|---|---|
| Custo e latência com vários agentes por turno | Proteções por turno, modelos baratos na triagem, cache de prompt, painel de custo por nó |
| Agentes em ciclo ou decisões ruins | Destinos e etapas restritos ao grafo, limites, detecção de ciclo, agente de contingência na saída de erro |
| Escopo grande (painel inteiro em React) | Migração em fases entregáveis e testadas; o Filament saiu na fase F |
| Diferenças entre provedores (ferramentas, raciocínio, saída estruturada) | Capacidades por modelo; recursos ausentes degradam com aviso no editor |

### D-118 — Claude Code com o plano pessoal (17/12/2026)

Tipo de conexão `claude_code`: roda o binário oficial `claude -p` com o login do plano do claude.ai do próprio usuário, para **uso pessoal em desenvolvimento**. Regras de uso da Anthropic: o login de plano é para uso individual; produtos que atendem terceiros devem usar chave de API. Por isso:

- desligado por padrão (`ANE_CLAUDE_CODE_ENABLED=false`), recusado em produção pelo driver, pelo painel e pelo `ane:check-production`;
- exceção para **teste no servidor** (22/12/2026): com `ANE_CLAUDE_CODE_ALLOW_PRODUCTION=true` é aceito em produção (o `ane:check-production` passa a avisar). A imagem de produção traz o CLI; como não há navegador no container, cole na conexão o token de `claude setup-token` (vale um ano, fica cifrado) ou defina `CLAUDE_CODE_OAUTH_TOKEN`. Não usar para atender clientes reais;
- o processo roda num diretório vazio, com `--tools=`, `--setting-sources ""` e `--strict-mcp-config`, e sem nenhuma variável `ANTHROPIC_*` (no `-p` uma chave de API teria prioridade e cobraria por token);
- uma chamada por vez (trava `ane:claude-code` no cache), para não estourar o limite do plano;
- ferramentas pelo schema de saída: o modelo responde `{"passo":"ferramenta",...}` ou `{"passo":"responder","resposta":...}` (`passo`, porque `acao` já é campo da saída dos agentes); sem imagens, sem raciocínio ao vivo (o texto aparece de uma vez); custo registrado como 0.

Conectar: `php artisan ane:provider:connect <tenant> claude_code --name="Claude (plano)"`. Risco: o Claude Code anunciou que `--bare` (que ignora o login do plano) vai virar o padrão do `-p`; se isso ocorrer, as chamadas passam a falhar com erro de login.

### D-119 — Preços de referência para OpenAI, Anthropic e Claude Code (17/12/2026)

As listagens de modelos da OpenAI e da Anthropic não trazem preço. `ModelPriceBook` guarda a tarifa padrão oficial (contexto curto, sem batch/flex/fast, sem sobretaxa de residência de dados), conferida em 17/12/2026 em developers.openai.com/api/docs/pricing e platform.claude.com/docs/en/about-claude/pricing. A correlação de nomes tira a data do final (`gpt-4.1-2025-04-14`, `claude-haiku-4-5-20251001`), trata `-healthcare` como o modelo base (mesmo preço na página) e resolve os apelidos do Claude Code (`sonnet` → `claude-sonnet-5-5`). Sem correspondência, procura o mesmo modelo no catálogo do OpenRouter do tenant (`openai/<id>`, `anthropic/<id com pontos>`). Modelos editados no painel mantêm o preço manual. No Claude Code o preço é só referência: a chamada custa 0. Modelos `gpt-live-*` (voz, cobrados por minuto) ficam sem preço. Revisar a tabela quando os fabricantes mudarem preços.

### D-120 — Agentes de supervisão: supervisores e gerentes (17/12/2026)

Agentes têm um tipo (`agents.kind`): **atendimento** (atendem no fluxo) ou **supervisão** (supervisores, gerentes da operação, coordenadores). Supervisores não entram como nó de fluxo (o validador recusa). Cada um tem, nas `settings` versionadas: `supervisiona` (agentes de atendimento), `amostragem` (% dos turnos revisados) e `corrigir_cliente`.

- **Quando:** depois do commit de cada turno (não dry-run), `SuperviseTurnJob` (fila `default`) escolhe os supervisores publicados que supervisionam algum agente que trabalhou na execução, sorteando pela amostragem.
- **O que o supervisor vê:** papel e instruções dos supervisionados, as últimas 30 mensagens da conversa (as do turno marcadas), cada passo dos agentes com saída, consultas e ferramentas usadas, e os retornos dele que ainda valem. Pode usar a base de conhecimento para conferir a informação.
- **O que devolve** (`SupervisionContract`): avaliação (`ok`/`ajustar`/`grave`), nota 0–10, resumo, retornos por agente (`bronca`/`sugestao`/`elogio`) e `correcao_cliente`.
- **Efeitos:** a revisão fica em `supervision_reviews` (aparece em Supervisão e no detalhe da execução); os retornos ficam em `agent_feedbacks`. Broncas e sugestões ativas (as 8 mais recentes) entram no contexto do agente em todo atendimento, na seção "Orientações da supervisão", até um admin arquivar. A correção vai ao cliente como mensagem do atendimento (`response.ready` com `origin: supervisao`, sem turno) se o supervisor tiver permissão e a conversa não tiver seguido (outro turno começou); senão fica registrada como `desligada` ou `atrasada`.
- O custo da revisão entra em Custos (propósito `supervisao:<chave>`).

### D-121 — Gerentes: relatórios, orientação aos supervisores e propostas com aprovação (17/12/2026)

Agentes de supervisão têm um nível nas `settings` versionadas: **supervisor** (revisa turnos, D-120) ou **gerente**. O gerente fica acima: `supervisiona` lista supervisores, não agentes de atendimento, e ele não revisa turnos. Decisões do usuário: o gerente só **propõe**; toda mudança no sistema espera a aprovação de uma pessoa (admin).

- **Configuração do gerente:** `permissoes` (o que pode propor: `prompt`, `modelo`, `conhecimento`, `parametro`, `fluxo`), `relatorio` (`diario`, `semanal`, `desligado`) e `repeticao` (broncas em 7 dias que acionam a análise; 0 desliga).
- **Quando roda** (`ManagerRunJob`): relatório periódico (`ane:gestao:relatorios`, de hora em hora, enfileira os devidos); erro repetido (depois de uma revisão com bronca, se o agente somou `repeticao` broncas em 7 dias e não houve análise dele nas últimas 24 h); ou pedido manual ("Gerar relatório agora").
- **O que vê:** números do período, as revisões dos supervisores (as graves primeiro), prompt publicado, modelo e orientações de cada agente de atendimento sob a equipe, os modelos habilitados com preço (referências `m1`, `m2`…), os parâmetros que pode propor, o fluxo ativo, as propostas recentes (com o motivo das recusas) e os retornos que já deu.
- **O que devolve** (`ManagementContract`): relatório em markdown (`management_reports`), retornos aos supervisores (viram `agent_feedbacks`; broncas e sugestões ativas entram na revisão seguinte do supervisor, em "Orientações da gerência") e propostas (`management_proposals`).
- **Validação** (`ProposalFactory`): tipo dentro das permissões; agente de atendimento sob o gerente; prompt novo diferente; modelo por referência válida; parâmetro na lista fechada `ManagementProposal::PARAMETERS`, numérico e diferente do atual. Proposta pendente igual não se repete. As descartadas ficam no relatório.
- **Aprovação** (tela Gestão, `ProposalService`, só admin, com auditoria; prompt e item da base podem ser editados antes): prompt e modelo publicam uma nova versão do agente (prompt vira manual); parâmetro publica uma nova versão do fluxo ativo; item da base vira uma versão a aprovar em Base de conhecimento depois da indexação; mudança de fluxo é marcada como aceita para a pessoa fazer no editor. Se o agente foi publicado de novo depois da proposta, ela fica **obsoleta**; se o agente ou o fluxo têm rascunho não publicado, a aprovação é recusada para não publicá-lo junto.
- O custo da análise entra em Custos (propósito `gestao:<chave>`).
- Supervisor e gerente criados no painel começam com as instruções recomendadas da função (`resources/prompts/agentes.instrucoes_supervisor.md` e `agentes.instrucoes_gerente.md`), editáveis.

### D-122 — Conversas de teste gravadas (17/12/2026)

A aba Conversa da página do agente guardava as mensagens só na tela (trocar de aba ou recarregar apagava). Agora cada conversa de teste fica em `agent_test_chats`, por agente e por pessoa do painel: a aba abre a mais recente, lista as anteriores e tem "Nova" e "Apagar". O servidor monta o histórico (até 40 mensagens, sem as falhas) e grava a resposta, o raciocínio, o tempo e o custo. Continua sendo teste do rascunho: não passa pelo fluxo nem pela supervisão (para isso, o Simulador).

### D-123 — Documentos personalizados no nó Mídia (17/12/2026)

Decisão do usuário: analisador e extrator no nó Mídia, sem um tipo de agente novo. Além de fatura de energia e identidade, o nó aceita até 10 tipos cadastrados (`documentos.personalizados`: chave, nome, descrição de como reconhecer, até 30 campos com tipo e obrigatório).

- A classificação recebe os tipos cadastrados (descrição no prompt, chave no enum do schema); as páginas do mesmo tipo num anexo viram um documento e são extraídas juntas, com os campos do cadastro.
- Segunda passada, cruzamento com o texto do PDF e "incompleto" valem como nos tipos do núcleo. Validação genérica pelo tipo do campo (CPF/CNPJ, data, número).
- Campos com o nome de um dado do fluxo são aplicados direto; os outros pelo mapa do nó.
- O validador do fluxo recusa chave reservada ou repetida, tipo sem nome ou descrição e campos inválidos.

### D-124 — Gerente cria e edita fluxos (17/12/2026)

Decisões do usuário: só gerentes, com a permissão `editar_fluxos` (desligada por padrão); editar é livre, colocar para atender clientes espera aprovação.

- Ferramentas do gerente: `ver_fluxo` (lista e JSON de qualquer fluxo, com problemas) e `salvar_fluxo` (cria um fluxo dele ou troca o rascunho de um fluxo dele que não esteja ativo; devolve os problemas). Fluxos das pessoas e o ativo são só leitura: para mudar o ativo, ele salva uma cópia. No máximo 5 fluxos por gerente; até 12 rodadas de ferramenta; nós sem posição são dispostos em colunas.
- `workflows.managed_by_agent_id` marca os fluxos do gerente.
- Proposta `ativar_fluxo`: só para fluxo do gerente, sem problemas. Aprovar publica e ativa. Fica obsoleta se o rascunho mudou depois da proposta ou se o fluxo ativo mudou (ativar descartaria a mudança).
- "Gerar relatório agora" aceita um pedido em texto ("monte um fluxo de pós-venda…"), que entra na análise.

### D-125 — Assistente do painel (17/12/2026)

Pedido do usuário: um chat no sistema, ligado ao plano do Claude, para dar instruções a um agente que mexe no sistema (montar fluxos, mudar prompts…). Tela **Assistente** (só admin; conversas de cada pessoa).

- **Modelo:** padrão é o plano do Claude (Claude Code, opus, depois sonnet), com troca por conversa para qualquer modelo com ferramentas. Em produção, onde o Claude Code fica desligado, vale o primeiro modelo da API.
- **Ferramentas:** `listar_agentes`, `ver_agente`, `listar_modelos`, `criar_agente`, `editar_agente`, `ver_fluxo`, `salvar_fluxo`, `buscar_base` e `pedir_confirmacao` (e, desde D-167, `buscar_conversas` e `ver_conversa`). Ele age com as permissões de quem pediu; toda mudança vai para a auditoria com motivo `assistente`.
- **Regra de aprovação mantida:** o assistente muda só rascunhos (agentes e fluxos, inclusive o rascunho do fluxo ativo). Publicar agente, publicar fluxo e publicar e ativar fluxo viram um cartão no chat com **Confirmar** e **Descartar**. Na mensagem seguinte, o modelo recebe a decisão como evento.
- **Execução** (`AssistantRunJob`): em segundo plano, até 20 rodadas de ferramenta por mensagem. Cada passo é gravado (`assistant_messages`) e a tela consulta o estado a cada 1,5 s. Uma conversa trabalha numa mensagem por vez.
- **Parar** (25/12/2026): o botão no lugar do Enviar libera a conversa na hora. A chamada em andamento é encerrada (o processo do Claude Code, em até 1 s; na API, quando chega o próximo pedaço da resposta) e nenhuma ferramenta nova roda. O que já foi salvo nos rascunhos fica. Uma execução parada nunca escreve por cima da seguinte: ela confere se ainda responde à última mensagem da pessoa.
- **Fila `long`** (conexão `redis-long`, `retry_after` de 2000 s, supervisor do Horizon com timeout de 1800 s) para o assistente, os gerentes e as revisões dos supervisores. Na `default`, `retry_after` de 200 s faria um job longo rodar duas vezes.

### D-126 — Anexos na aba Conversa do agente (17/12/2026)

Pedido do usuário: anexar arquivos na conversa de teste do agente.

- **Formatos:** imagem (JPG, PNG, WEBP, HEIC) ou PDF, um por mensagem, com o mesmo limite de upload da mídia. O texto da mensagem fica opcional quando há anexo.
- **Conversão** (`TestAttachments`): o arquivo vira JPEG sem metadados (lado maior de 1600 px). Do PDF, as 5 primeiras páginas viram imagem a 120 dpi e a camada de texto vai junto, até 30 mil caracteres.
- **Ao modelo:** os 3 anexos mais recentes vão como imagem, se o modelo lê imagens (capacidade "Imagens"). Todo anexo leva uma etiqueta ("[Anexo do cliente: …]") e, no PDF, o texto extraído. Um modelo sem leitura de imagem recebe só a etiqueta e o texto do PDF. O Claude Code recebe imagens desde D-165.
- **Guarda:** no disco de mídia, em `{tenant}/testes-agente/{conversa}/`. A tela mostra miniaturas pela rota `testes/{conversa}/anexos/{mensagem}/{página}` (só da própria pessoa). Apagar a conversa apaga os arquivos.
- Isso testa o agente lendo o arquivo direto. O extrator do nó Mídia (documentos e campos) continua sendo testado pelo **Simulador**, que passa pelo fluxo ativo.

### D-127 — Supervisão nas conversas de teste, no modo local (17/12/2026)

Pedido do usuário: uma opção nas configurações para as conversas da aba Conversa do agente passarem por todo o processo de supervisão, no modo local.

- **Tela Configurações** (só admin), seção "Modo local": a chave "Supervisão nas conversas de teste" fica guardada no tenant (`settings.testes.supervisao`) e na auditoria (`settings`). Só vale com `APP_ENV=local` (`ane.local_mode`) e nunca em produção. Fora do modo local, a chave aparece desligada e não pode ser ligada.
- **Ligada:** depois de cada resposta da aba Conversa, o `SuperviseTestChatJob` (fila `long`) chama os supervisores que supervisionam aquele agente, **sem amostragem**. Cada um faz a revisão completa: nota, avaliação, retornos, correção e gatilho do gerente (`afterReview`).
- **Revisão:** `supervision_reviews` ganhou `test_chat_id`, `test_agent_id` e `test_message_id`, e conversa, turno e execução passaram a ser opcionais. O supervisor recebe a conversa de teste, com o turno marcado e a observação de que é o rascunho, sem fluxo e sem ferramentas.
- **Correção:** com permissão de falar com o cliente, a correção entra na própria conversa de teste, logo após a resposta revisada. Se a pessoa já mandou outra mensagem, fica como "atrasada", igual num atendimento real.
- **Retornos são reais:** as broncas e sugestões valem para o agente também nos atendimentos de clientes. A aba Conversa passou a pôr as orientações ativas da supervisão no prompt, como o atendimento real.
- **Na tela:** a revisão aparece embaixo da resposta, e a tela consulta a cada 3 s até ela chegar (no máximo 3 min). Na tela de Supervisão, ela tem o link "conversa de teste". No relatório do gerente, vem marcada como "(conversa de teste)".

### D-128 — Arquivos na base de conhecimento (18/12/2026)

Pedido do usuário: anexar PDFs e imagens à base (informativos, prompts, faturas de energia e documentos de identificação) para os agentes usarem como referência.

- **Cadastro:** o diálogo de documento tem as opções "Texto" e "Arquivo (PDF ou imagem)". O arquivo cria uma versão em `extracting`, guardada no disco de mídia em `{tenant}/conhecimento/{documento}/`. Imagens são guardadas em JPEG, sem EXIF nem GPS.
- **Leitura** (`KnowledgeFileReader`, `ReadKnowledgeFileJob` na fila `long`):
  - Página de PDF com texto (a partir de 120 caracteres) usa a camada de texto, sem custo.
  - Página escaneada e imagem vão para um **modelo com visão do painel** (o último usado fica lembrado em `conhecimento.modelo_leitura`), de 4 em 4 páginas, até 40 páginas.
  - O modelo transcreve em Markdown. Em faturas, contas e documentos, começa por "Como é este documento" (layout e onde fica cada campo).
  - O texto lido vira o conteúdo da versão, que segue para a indexação.
- **Mascarar dados pessoais** (ligado por padrão no diálogo): tudo passa pelo modelo, e nome, CPF, RG, endereço, telefone e números de documento viram marcadores ([NOME], [CPF]…), mantendo formato e layout. O que está na base pode ser repetido pelos agentes a qualquer cliente.
- **Revisão humana mantida:** a versão só é consultada depois de aprovada. A tela pede para conferir o texto lido em "Conteúdo" antes de aprovar e atualiza sozinha durante a leitura e a indexação. O arquivo original abre só para admin, e cada abertura vai para a auditoria.
- **Chave da OpenAI:** sem `OPENAI_API_KEY` no `.env`, os embeddings da base e a análise de mídia (`OpenAiProvider`) usam a chave da conexão OpenAI do painel do tenant. Antes disso, a base não indexava nada neste ambiente.

### D-129 — Envio em lote na base de conhecimento (18/12/2026)

Pedido do usuário: anexar vários arquivos de uma vez.

- **Botão "Lote"** na Base de conhecimento. Categoria, modelo de leitura e máscara de dados pessoais valem para todos. Cada arquivo vira um **documento novo**, com o título vindo do nome do arquivo (editável antes de enviar), e segue o fluxo da D-128: leitura, indexação e aprovação de cada um.
- **Um arquivo por requisição** (`POST conhecimento/lote`, JSON), na ordem, com o andamento de cada arquivo na tela. Assim o limite de envio (`post_max_size` de 55 MB, `client_max_body_size` do nginx) vale por arquivo e não pelo lote inteiro. Um erro num arquivo não para os outros. São até 50 arquivos por lote, com até 20 MB cada (`ane.knowledge.max_file_bytes`, abaixo do `upload_max_filesize` do `docker/php.ini`).
- **Ambiente local:** o PHP do sistema limitava uploads a 2 MB. O servidor de desenvolvimento passa a subir com `PHP_INI_SCAN_DIR=":$PWD/docker"`, que aplica o `docker/php.ini` (README).
- **Categoria ajustada** (correção do primeiro uso): a categoria é normalizada no servidor e na tela (minúsculas, sem acento, espaços viram `_`; ex.: "Prompts da Ane" → `prompts_da_ane`). A tela mostra como ela vai ficar, os erros aparecem em português, e "Tentar de novo" reenvia os arquivos que falharam.

### D-130 — Pastas e etiquetas na base de conhecimento (18/12/2026)

Pedido do usuário: dividir a base por pastas e classificar por etiquetas.

- **Pastas** (`knowledge_folders`, até 5 níveis): só organizam o painel. Na lateral há uma árvore com contagem (incluindo subpastas), "Todos" e "Sem pasta"; é possível criar pasta e subpasta, renomear e apagar (só pasta vazia). Mover uma pasta para dentro dela mesma é recusado. O documento muda de pasta pelo quadro "Pasta / Etiquetas" no topo, e o Novo e o Lote já escolhem a pasta, que vem preenchida com a pasta aberta.
- **Etiquetas** (`knowledge_documents.tags`, jsonb com índice GIN): até 20 por documento, em minúsculas e sem repetição. Servem de filtro na lateral (os documentos precisam ter todas as etiquetas marcadas), com sugestões das etiquetas já em uso. O Novo e o Lote aplicam as mesmas etiquetas a todos os documentos.
- **Agentes:** a ferramenta `base_conhecimento` ganhou o parâmetro opcional `etiquetas`, com as etiquetas em uso como opções. Quando ele é preenchido, a busca considera só documentos com alguma delas (`jsonb_exists_any`). Os trechos voltam com as etiquetas. As categorias do fluxo (`conhecimento.categorias`) continuam valendo.
- A lateral também ganhou uma busca por título ou categoria.

### D-131 — Assistente com o Claude Code: tempo e contexto (18/12/2026)

Problema real: um passo do assistente pelo plano do Claude passou dos 100 s do Claude Code e a conversa parou. A causa foi o contexto acumulado: cada passo reenvia a conversa inteira, e as fichas de agente de até 40 mil caracteres se repetiam em todo passo, além dos prompts reescritos inteiros.

- **Tempo por pedido:** `ChatRequest.timeoutS` (o Claude Code respeita). O assistente usa `ane.claude_code.long_timeout_s` (`ANE_CLAUDE_CODE_LONG_TIMEOUT_S`, padrão 300 s). O resto continua com `timeout_s` (100 s). O estouro vira uma mensagem clara, não mais "falha inesperada".
- **Contexto encurtado** (`PanelAssistant::compact`): fora das 6 mensagens mais recentes, resultados de ferramenta com mais de 2500 caracteres e textos longos nos argumentos (como um prompt já aplicado) são cortados, com a nota "chame a ferramenta de novo se precisar". As mensagens recentes vão inteiras.

### D-132 — Conversa de teste passa pelo fluxo ativo (18/12/2026)

Problema real: o fluxo "Análise de arquivos" estava ativo, mas as faturas enviadas na Conversa de teste da Mariana não rodaram o fluxo. Essa conversa falava direto com o rascunho do agente (`AgentTester`), e o histórico de execuções ficou vazio.

- **Regra:** se o agente está no fluxo ativo, a Conversa de teste dele passa **sempre** pelo fluxo, sem opção de pular. O caminho é o de um cliente real: gatilho, nó de mídia, agentes, supervisão e execução no histórico. Se o agente não está em nenhum fluxo ativo, a conversa continua direto com o rascunho, com um aviso na tela.
- **Rascunho no fluxo:** o agente testado roda com o **rascunho** (`Agent::draftVersion()`, versão sem id); os demais agentes rodam com a versão publicada. O pedido vai no contexto da mensagem (`rascunho_agente`). Ele só vale em conversas `simulador:`: clientes reais sempre usam a versão publicada, mesmo que o contexto peça outra coisa (há teste para isso). Os passos com rascunho ficam com `agent_version_id` nulo, e a supervisão revisa o rascunho.
- **Rotas:** `GET /agentes/{agent}/testes-fluxo[/{chave}]` e `POST /agentes/{agent}/testes-fluxo`. A tela usa o `Simulator`, cujo `state()` atende também o Simulador.

### D-133 — Turno repetindo sem fim quando a gravação do resultado falha (18/12/2026)

Problema real: uma mensagem na conversa de teste rodou o fluxo mais de 15 vezes, e nenhuma resposta voltou. A causa foi a origem da mudança de etapa: ela é a chave do agente (`mariana_atendente_senior`, 24 caracteres), e `state_events.origin` tinha 20. O commit do turno quebrava, era desfeito, e o job repetia na hora: rodava o fluxo e os modelos de novo, sem limite.

- `state_events.origin` passou para 80 caracteres (as chaves de agente têm até 60).
- Exceção no commit do turno agora passa por `fail()`: conta como falha, com espera e limite (`ane.turn.max_failures`), em vez de repetir o job imediatamente.

### D-134 — Botão parar nas conversas de teste (18/12/2026)

Enquanto a resposta é gerada, o botão de enviar vira ■ parar, como no ChatGPT e no Claude.

- **Pelo fluxo:** `POST /agentes/{agent}/testes-fluxo/{chave}/parar` chama `Simulator::stop()`.
  - Turno ainda juntando mensagens ou esperando anexos: fica `discarded` na hora, e o fluxo nem roda.
  - Turno rodando: `TurnCancellation` (cache, 15 min) é conferido em `RunState::checkGuards` antes de cada passo e de novo depois do último modelo. A chamada ao modelo já em andamento termina, mas nada mais roda e nada é entregue.
  - A execução fica `descartada`. A parada nunca segue pela saída de erro do nó.
- **Direto com o agente:** o navegador cancela a espera e chama `POST /agentes/{agent}/testar/parar` com o `request_id`. O servidor guarda só a mensagem da pessoa, sem a resposta.

### D-135 — Chave de cache da OpenAI com no máximo 64 caracteres (18/12/2026)

Problema real: uma fatura em PDF enviada pela conversa de teste falhou na leitura. A OpenAI respondeu 400: *"Invalid 'prompt_cache_key': string too long… maximum length 64"*, porque as chaves de mídia (`midia.classificacao:{id}:{hash}`) passavam do limite. `PromptCacheKey::fit()` mantém chaves de até 64 caracteres; as maiores viram prefixo legível + hash, com exatamente 64 e estáveis, então o cache continua valendo. A regra vale nos dois caminhos da OpenAI: `OpenAiProvider` (mídia) e `OpenAiDriver` (agentes).

### D-136 — Falha técnica na leitura de arquivo não vira "foto ilegível" (18/12/2026)

Problema real: com a leitura do PDF falhando por erro nosso (D-135), a Mariana disse ao cliente que a fatura "não ficou legível" e pediu outra foto. Ela recebia só `analise_falhou: true`, sem explicação, e o prompt dela manda usar a mensagem de foto ilegível quando nada é lido.

- O resumo de cada arquivo para os agentes ganhou `situacao`: `lido`, `com_problemas` (rejeitado ou com problemas de qualidade) ou `falha_tecnica`.
- Com `falha_tecnica`, a seção "Arquivos recebidos" traz uma nota explícita: o erro é do sistema, não do arquivo. Não falar em ilegível ou ruim; pedir para reenviar o mesmo arquivo.
- O detalhe técnico do erro não vai para o agente.

### D-137 — Fatura com os campos dos Analisadores e fluxo "Análise de arquivos" (19/12/2026)

Pedido do usuário: um fluxo que analise faturas de energia e documentos de identificação, em PDF e imagem, com base nos prompts "Analisador" (documento e fatura, por imagem e por PDF, que estão na base de conhecimento), e entregue os dados certinhos ao agente de atendimento.

- **Sem agentes analisadores:** a classificação (fatura × identidade, frente/verso/ambos) e a extração continuam no nó Mídia (D-123). Agentes do fluxo não recebem as imagens; recebem o resumo em "Arquivos recebidos" e os valores em "Dados do cliente".
- **Schema da fatura** (`resources/extraction/fatura_energia.json`) ganhou o que os Analisadores pedem: `cep`, `uf`, `historico_consumo`, `itens_fatura` e `financiamento_parcela`. As descrições trazem as regras deles: CNPJ da EDP não é do cliente, frases de débito e de quitação (débito automático não conta), e "baixa tensão" não é baixa renda. As normalizações (estado por extenso, distribuidora pelo estado, título do CRM) ficam fora da extração, que só transcreve.
- **Tipo de campo `resumo`:** um valor que o modelo monta a partir de várias partes (histórico, lista de itens) nunca aparece literal no texto do PDF. Por isso o `crossCheck` não o confere nem o penaliza; antes, a confiança caía para cerca de 0,47 e o campo não era aplicado.
- **Schema do núcleo sincronizado:** `ExtractionSchemaRepository::get()` usa o schema próprio do tenant, se houver; senão, sincroniza com o arquivo. Antes, uma mudança no arquivo nunca chegava a um ambiente que já tinha uma versão gravada.
- **Fluxo "Análise de arquivos":** gatilho (sem `retomar_responsavel`, para todo turno passar pelo nó Mídia) → Mídia → Eduardo → Resposta final (com texto padrão na saída de erro). Campos do fluxo com os mesmos nomes da extração, e mapa `nome→documento_nome`, `tipo→documento_tipo`, `lado→documento_lado`. Obrigatórios da fatura: titular, UC, endereço, valor e mês de referência. Parâmetro `fatura.idade_max_meses = 3` (90 dias). Sem nó Validador: a regra de vazamento de instruções recusaria os textos-modelo do prompt.
- **Supervisão:** o supervisor só vê papel e instruções do supervisionado (até 3000 caracteres), não o prompt. Com as instruções vazias, ele julgou como "grave" as regras comerciais oficiais (15%, mínimo de R$ 200). As regras foram resumidas nas instruções do Eduardo, e as broncas erradas foram arquivadas.
- **Outra conta da família:** quando a conta é inelegível (valor abaixo do mínimo, Grupo A, baixa renda, energia injetada), o Eduardo oferece analisar outra conta da família. Para isso funcionar, uma fatura válida nova substitui a anterior no nó Mídia (`GraphRunner::replaceInvoice`): os campos da fatura que a nova não traz e que vieram de documento são apagados. Antes, a conta de um parente herdava `baixa_renda`/`energia_injetada_kwh` da primeira e a guarda de impedimentos a recusava de novo.

### D-138 — Supervisor ajusta o prompt do atendente em erro repetido (19/12/2026)

Decisão do usuário: quando o supervisor dá uma bronca ou sugestão sobre um erro que se repete, ele pode corrigir o prompt do atendente sozinho, sem aprovação; mas precisa se manter estável. Liga-se por supervisor (`ajustar_atendente`, padrão desligado; `ajustes_por_dia`, 1 a 5, padrão 2).

- **Como o supervisor pede:** com a permissão ligada, ele recebe no system o prompt publicado de cada supervisionado (só a versão no ar) e cada retorno ganha `repete` (referência `r1`, `r2`… de um retorno dele que ainda vale), `trecho_atual` (copiado literalmente do prompt) e `trecho_novo`. As instruções pedem troca mínima, no máximo uma por revisão, nunca contra as instruções do agente, a base ou um trecho fixo, e na dúvida só o retorno.
- **Travas, todas no servidor (`PromptEditor`):** o retorno citado em `repete` precisa ser do mesmo supervisor para o mesmo agente e de **outra conversa**; só atendimento real ou do Simulador (não a conversa de teste do agente); o atendimento revisado usou a versão publicada e o agente não tem rascunho pendente; limite por dia; `trecho_atual` de 15 a 1500 caracteres que aparece uma única vez; `trecho_novo` até 2000 e crescimento de até 800 caracteres; nada dentro de `[FIXO]`…`[/FIXO]`; não troca um trecho que a supervisão escreveu há menos de 7 dias; não refaz o que uma pessoa desfez. Recusas ficam registradas com o motivo e o retorno continua valendo como orientação.
- **Ao aplicar:** troca o trecho, põe o prompt em modo manual e publica uma nova versão (`published_by = supervisao:<chave>`); os dois retornos (o novo e o repetido) são arquivados, porque viraram regra do prompt.
- **Trechos fixos:** linhas `[FIXO]` e `[/FIXO]` no prompt protegem o que só uma pessoa altera; as marcações saem antes de o prompt ir ao modelo (`PromptLocks::strip` no `AgentRunner` e no `AgentTester`). No Eduardo ficam fixos: regras comerciais oficiais, o que não dizer no começo, a etapa 1 (recepção), encerramento automático e Grupo A, e outra conta da família.
- **Painel:** configuração na aba Configurações do supervisor; na aba Retornos do atendente, "Ajustes da supervisão no prompt" mostra antes/depois, versão e motivo das recusas, com **desfazer** (volta o prompt da versão anterior em nova versão, se o agente ainda está na versão do ajuste). Tabela `supervision_prompt_edits`.

### D-139 — Supervisão antes do envio: uma resposta só, já corrigida (19/12/2026)

Decisão do usuário: a resposta do agente só vai ao cliente depois que o supervisor revisa. Se houver erro, o supervisor manda a versão corrigida no lugar, numa resposta só (antes, a resposta errada saía e a correção chegava depois, como mensagem extra).

- **Onde:** `AgentTurnHandler::superviseBeforeSend`, depois do grafo e antes de empacotar a resposta, dentro do turno. Os supervisores sorteados pela amostragem rodam `Supervisor::reviewBeforeSend` com o rascunho, o estado e as análises de mídia do turno (ainda não confirmados). O supervisor recebe a resposta marcada como "AINDA NÃO ENVIADA" e o contrato pede que `correcao_cliente` seja a resposta completa que vai no lugar (até 2 mensagens, sem "corrigindo", sem citar revisão).
- **Troca:** só se o supervisor tem `corrigir_cliente`; a revisão fica com `correction_status = substituida` e a resposta original em `original_reply` (o painel mostra riscada); evento `supervisao.substituiu` na execução. Gatilho do gerente e ajuste do prompt (D-138) valem como antes.
- **Tempo:** a revisão usa no máximo `ane.supervision.before_send_budget_s` (60 s) e nunca passa de 130 s desde o início do turno (o job do turno tem 150 s). Cada chamada ao modelo recebe o tempo que resta (`ChatRequest::timeoutS`, agora respeitado pelos drivers OpenAI, compatíveis e Anthropic). Sem tempo, com falha do modelo ou quando a resposta é a mensagem padrão de impedimento documental, a resposta do agente segue como está.
- **Depois do envio:** o `SuperviseTurnJob` continua, mas não revisa de novo quem já revisou; se a revisão antes não coube no tempo, a de depois registra a correção como não enviada (não manda segunda mensagem). Com `ANE_SUPERVISION_BEFORE_SEND=false`, volta o comportamento antigo (correção como mensagem extra).
- A conversa de teste da aba Conversa do agente fora do fluxo (D-127) continua com a revisão depois da resposta.

### D-140 — Mensagem padrão de impedimento documental (19/12/2026)

A partir de uma revisão do supervisor: a mensagem de baixa renda chamava o cliente pelo nome do **titular** da fatura (o cliente era Leonardo, a conta do Filipe), usava três emojis numa negativa e o registro do turno mantinha o motivo e as notas que o agente tinha escrito antes da guarda (pedido de reenvio que não foi feito).

- `DocumentImpediments::message($motivos, $nomeCliente, $titular)`: chama pelo `nome_cliente`; diz "em nome de [titular]" quando o titular parece ser outra pessoa; explica o motivo (Tarifa Social/Baixa Renda ativa ou energia injetada) sem emoji; oferece analisar outra conta da família (pais, filhos, irmãos ou cônjuge).
- `ImpedimentGuard`: o motivo da etapa e as notas passam a ser só os do impedimento.

### D-141 — Admin edita o que a supervisão produziu (19/12/2026)

Um admin pode corrigir, no painel, a avaliação, os retornos e os ajustes no prompt feitos pelo supervisor. Cada item editado guarda `edited_by`/`edited_at` e mostra "editado por"; a edição entra na auditoria.

- **Revisão** (cartão em Supervisão, Execuções, Agente e conversa de teste → "editar avaliação"): avaliação (ok/ajustar/grave), nota e resumo. `PATCH /supervisao/revisoes/{id}`.
- **Retorno** (no cartão da revisão e na aba Retornos → "editar"): texto e tipo. Virar elogio tira do contexto do agente; de elogio para bronca ou sugestão volta a valer; um retorno arquivado continua arquivado (para isso existe "reativar"). `PATCH /supervisao/retornos/{id}`.
- **Ajuste no prompt** (aba Retornos → "Ajustes da supervisão no prompt" → "editar"): `PromptEditor::amend` troca o trecho do ajuste no prompt e publica uma nova versão (`published_by` = a pessoa). É recusado se o trecho já não estiver no prompt, se houver rascunho não publicado ou se o texto tiver marcação `[FIXO]`. "Desfazer" continua voltando ao prompt de antes do ajuste.

### D-142 — Fechamento fixo da adesão pelo fluxo (19/12/2026)

O Eduardo (gpt-6.1-sol) improvisava o fim da conversa ("vamos encaminhar o termo", "confirme seu e-mail") em vez da mensagem final do roteiro, mesmo com o prompt corrigido (v17, que também tirou a pergunta "Está tudo correto?", que não existe no roteiro oficial). O fechamento passou a ser garantido pelo fluxo:

- **Fluxo "Análise de arquivos" (v6):** depois do Eduardo, `coleta_completa` desvia para a resposta dele se houver qualquer pendência: já concluído, sem e-mail, sem nome, documento sem os dois lados, sem fatura, fatura abaixo de R$ 200, energia injetada, etapa `encerrado` ou `grupo_a`. Em seguida, `confere_titular` exige que o nome do documento seja parecido com o do titular (se não for, o Eduardo pede esclarecimento). Por fim, `ultimo_item` escolhe a confirmação ("recebi seu documento! ✅" se chegou arquivo, "recebi seu email: … ✅" se não) e o Transformar põe essa confirmação mais a mensagem final literal no lugar da resposta do Eduardo, com etapa `concluido` e `adesao_concluida = sim` (não repete).
- **Motor:**
  - Transformar com `substituir_mensagens`.
  - Condição com operador `parecido` (mesmo primeiro nome e mesmo último sobrenome, sem acentos nem partículas) e valor que pode ser outro campo (`{{dados.x}}`).
  - Nó Mídia soma frente e verso de arquivos separados em `ambos`, inclusive quando o verso é marcado como parte do mesmo documento.
  - Mensagens só do fluxo não passam pela revisão antes do envio.

### D-143 — Fluxo envia imagem ao cliente; exemplo de como enviar a fatura (19/12/2026)

- **Imagem no fluxo:** o nó Transformar ganhou a atribuição "Imagem ao cliente". O admin envia o arquivo pelo editor (JPG, PNG ou WebP, até 5 MB; `POST /fluxos/imagens`). O arquivo fica em `saida/<tenant>/<sha>.<ext>` no disco de mídia, fora da purga de anexos de clientes (`FlowImages`).
- **Entrega:** a mensagem sai como `type: image`, com `image_url` (URL assinada sem validade, rota `flow.image`, sem sessão) e `mime`; `text` vem vazio (ver `docs/openapi.yaml`). O link usa o `APP_URL`, que em produção precisa ser público para o integrador baixar a imagem.
- **Limite de mensagens e histórico:** imagens não contam em `saida.max_mensagens` nem se juntam a textos. No histórico do agente e na revisão do supervisor, a imagem aparece como "[imagem de exemplo enviada pelo fluxo]".
- **Supervisão antes do envio:** revisa só o que o agente escreveu; o que o fluxo acrescentou (textos fixos e imagens) segue depois da resposta, mesmo se ela for substituída.
- **Fluxo "Análise de arquivos" (v7):** `pede_fatura` (etapa `fatura`, sem fatura lida e sem `exemplo_fatura`) leva a `exemplo_fatura`, que envia a imagem de exemplo e o texto de como baixar o PDF digital, uma vez só. O prompt do Eduardo (v18) avisa que o sistema envia esse material.

### D-144 — Unidade da Allp Fit, etapas como memória e retomada de cliente que volta (19/12/2026)

- **Unidade da Allp Fit:**
  - Novo campo `unidade_academia`. Vem da mensagem inicial ("Sou aluno(a) da Allp Fit Unidade Americana - SP...") ou é perguntada logo depois do nome; em último caso, antes do e-mail.
  - O fechamento fixo (D-142) passou a exigir a unidade.
  - As instruções do Eduardo, que o supervisor lê, dizem que a unidade é obrigatória. Sem isso, o Wendson trocava a pergunta pela do valor e dava bronca.
- **Etapas (fluxo v8):** "Dados complementares" virou duas etapas, `email` e `documento`. Cada etapa tem uma descrição que diz quando o cliente está nela, e o prompt (v19) explica como classificar: pelo que a conversa espera do cliente depois da resposta; dúvida não muda a etapa; `motivo_etapa` diz o que está pendente.
- **Quem classifica:** continua sendo o atendente, na mesma resposta estruturada: sem custo nem espera a mais, e quem conduz sabe o que acabou de pedir. As etapas determinísticas são do fluxo (`concluido`, `grupo_a`), e o supervisor confere a classificação (prompt do Wendson). Um agente classificador separado só vale a pena se a classificação do atendente se mostrar errada com frequência.
- **Cliente que volta:**
  - A conversa, os dados, a etapa e as notas ficam salvos sem prazo, e o histórico traz as últimas 30 interações.
  - O `ContextBuilder` avisa na Situação quando a última mensagem tem um dia ou mais ("há 35 dias... o cliente está voltando: retome de onde parou") e marca no histórico as pausas longas com a data.
  - O prompt manda retomar pelo nome, lembrando o que falta e sem recomeçar.

### D-145 — Trava dos testes e backup diário (19/12/2026)

- **Trava:** os testes recriam o banco, e dentro do container as variáveis do `.env` prevaleciam sobre o `phpunit.xml`. Agora `phpunit.xml` força o ambiente de teste e `tests/Support/GuardsTestDatabase` recusa rodar fora de `ane_test*` e dos bancos 14 e 15 do Redis.
- **Backup:** o serviço `backup` do `compose.yaml` grava um `pg_dump` por dia em `backups/` (fora do git, guarda 14 dias, não grava banco vazio).

### D-146 — Pesquisa de satisfação (CSAT), em teste (19/12/2026)

- Quando o atendimento termina, o sistema acrescenta uma pergunta de 1 a 5, uma vez por conversa. A nota é lida sem modelo (`SatisfactionTurnHandler`, em volta do motor); qualquer outra resposta segue para o atendimento normal.
- Liga e desliga em Configurações (`equipe.csat`; padrão desligado).

### D-147 — Índices e classificação (19/12/2026)

- **Fonte:** tudo sai do que já é gravado (turnos, execuções, revisões); `TeamMetrics` carrega e `TeamFacts` calcula. Índice sem dados é `null`, nunca zero. As conversas do simulador contam enquanto `equipe.simulador` estiver ligado.
- **Definições:** venda = etapa `concluido` (o contrato assinado entra quando o dado existir); perda = `encerrado`; TME = da mensagem à resposta; TMA = tempo ativo, sem pausas acima de 30 minutos; FCR = encerrado sem o cliente voltar em 7 dias (a primeira hora não conta); abandono = 24 horas sem resposta do cliente; CSAT = parcela de notas 4 e 5.
- **Classificação:** nota de 0 a 100 com o cálculo aberto na tela, e mínimo de 5 conversas para entrar. A conversão vale 100 pontos em 40%. Supervisão e gerência são medidas pelo resultado da equipe, sem a nota de qualidade, que é dada por quem supervisiona.

### D-148 — Reuniões das equipes (19/12/2026)

- **Agenda (Brasília):** 6h Daily (segunda: semanal, com Review, Retrospectiva e Planning), 12h e 18h checkpoint, 0h fechamento do dia. O supervisor conduz a das 6h, 12h e 18h; o gerente, a das 0h e a semanal. Uma equipe por vez, a cada 15 minutos. Também dá para convocar uma pela tela.
- **Execução:** `ane:equipe:reunioes` roda a cada minuto e enfileira `TeamMeetingJob` (fila `long`). Atraso de até 2 horas ainda acontece; depois disso fica registrada como perdida. Sem atendimento no período, registra sem chamar modelo.
- **Conteúdo:** os números e a cobrança das metas são do sistema. O modelo escreve falas, elogios, broncas, combinados, metas, ata e propostas. Broncas, elogios e combinados viram retornos do agente; propostas seguem a aprovação de sempre (`meeting_id` liga à reunião).
- **Ritmo:** o modelo escreve tudo de uma vez; as falas aparecem a cada 6 segundos na tela.
- **Atendimento:** a reunião não ocupa o atendente. Quem recebe cliente aparece voltando à PA e retorna à sala depois.

### D-149 — Escritório (19/12/2026)

- Planta vista de cima (`pages/Office`): uma sala por equipe, gerência e sala de reunião. O estado vem de `/escritorio/estado` (a cada 2,5 segundos e nos eventos de execução). Todo movimento corresponde a algo gravado; nada é encenado.
- O desenho é SVG próprio (`furniture.tsx`), com cores em `.office` (`app.css`) para os dois temas. Cada fileira aparece inteira (o que sobra é PA vaga), as janelas seguem o dia e a noite de Brasília, e a convivência é só cenário.
- A tela Reuniões usa as mesmas peças (`Meetings/Scene.tsx`): ao vivo acompanha a última fala; depois permite rever a reunião fala por fala.
- `plan.ts` calcula posições e caminhos conforme o número de equipes; respeita a preferência por menos movimento.

### D-145 — "Cortado" só invalida a fatura quando falta informação (19/12/2026)

Um print da fatura digital (Equatorial) com a página 1 inteira e todos os campos lidos foi recusado como "cortado", porque o print terminava no meio da página 2. Print nunca mostra os cantos do papel, então qualquer corte na borda derrubava a fatura.

- **Regra (`ProblemConsolidator`):** o corte apontado pelo modelo só vira problema quando algum campo obrigatório do fluxo não foi lido, está ilegível ou tem confiança baixa.
- **Prompt de classificação:** o corte de uma página seguinte na borda de um print não conta como cortado.
- `ane.media.pipeline_version` passou para 2. Ao reenviar a mesma imagem, o sistema reaproveitava a análise antiga, que ainda tinha o "cortado". Regra: toda mudança na análise de arquivos sobe essa versão.

### D-150 — Supervisor sugere outro modelo para o atendente (19/12/2026)

- **Permissão:** `sugerir_modelo` na configuração do supervisor (tela do agente). Desligada nos que já existiam, ligada nos novos.
- **Quando:** só nas reuniões que ele conduz, com os índices do período e dos últimos 7 dias, o modelo atual e os preços. É o último recurso: problema que continua depois de orientação e ajuste de prompt, ou modelo mais barato com a mesma qualidade.
- **Aprovação:** vira proposta em Gestão, com os preços dos dois modelos. Só admin aprova, e aprovar publica uma nova versão do atendente.
- **Sem insistência:** não repete proposta pendente, espera 30 dias para o mesmo modelo recusado e 3 dias depois de uma troca. Numa reunião pedida por uma pessoa, só a pendente bloqueia. Modelo que não aceita as ferramentas do atendente é descartado.
- **Obsoleta:** proposta de modelo (também a do gerente) só perde a validade se o modelo do atendente mudou; um ajuste de prompt no meio do caminho é mantido.

### D-146 — CNH-e em PDF e saldo de créditos zerado (19/12/2026)

Dois defeitos na leitura de arquivos impediam o fechamento fixo (D-142):

- **CNH-e em PDF.** O texto embutido no PDF da CNH-e traz só cabeçalho e assinatura digital; os dados ficam numa imagem. A conferência com o texto não achava nada, cortava a confiança de todos os campos pela metade (0,99 → 0,5) e o nó Mídia não aplicava o documento. Resultado: "documento incompleto" e nada de mensagem final, embora a análise dissesse "frente e verso".
  - O texto do PDF só serve de conferência quando traz pelo menos um dado do documento (`DocumentValidator::textHasData`).
  - Campos do tipo `classificacao` (tipo e lado do documento) não são conferidos com o texto, como já acontecia com `resumo`.
- **Saldo de créditos zerado.** "Saldo de créditos expirados no ciclo ref 12/26: 0,00 kWh" virava o número 12260, porque os dígitos da frase inteira eram lidos como um número só. Isso marcava energia injetada e encerrava o atendimento. Agora vale a quantidade em kWh da frase; a frase inteira só é lida como número quando é só um número.
- `ane.media.pipeline_version` passou para 4.

### D-147 — E-mail capturado da mensagem e aviso de impedimento uma vez só (20/12/2026)

- **E-mail (`ClientTextCapture`).** Quando a mensagem do cliente neste turno tem exatamente um e-mail válido e o agente não informou o campo, o e-mail é gravado em todo campo do fluxo do tipo `email` (como confirmado; evento `dados.capturado_da_mensagem`).
  - O valor que o agente informar prevalece.
  - Dois e-mails diferentes na mesma mensagem são ambíguos e não são gravados.
  - Motivo: o agente respondia "recebi seu e-mail" sem gravá-lo quando o e-mail chegava antes de ser pedido, e o fechamento fixo (D-142) nunca saía.
- **Impedimento (`ImpedimentGuard`).** A mensagem padrão de impedimento sai uma vez. Depois do aviso, se não chegou neste turno outra fatura com impedimento:
  - o agente responde normalmente (evento `impedimento.ja_avisado`);
  - não pode passar a vez nem sobrescrever os campos do impedimento;
  - a Situação do contexto diz que a conta foi recusada, que o cliente já sabe e que se pode analisar outra conta da família.
  - Uma fatura nova com impedimento dispara a mensagem padrão de novo.

### D-151 — Bem-estar dos agentes: satisfação, sobrecarga, delírio e felicidade

Níveis de 0 a 100 das últimas 24 horas, calculados por `Wellbeing`/`WellbeingFacts` com as partes abertas. São sinais da operação, não sentimentos: o agente não é perguntado e os níveis não entram no prompt dele. Parte sem dados sai da conta; com poucos dados o nível é nulo. Supervisor e gerente têm só satisfação e sobrecarga.

- **Delírio** vem do campo `erros` da revisão do supervisor (`supervision_reviews.error_types`): `inventou`, `insistiu` e `ignorou_cliente`. `regra` e `forma` não contam. Revisões antigas não têm a classificação.
- **Aviso** (`DeliriumWatch`, `agent_alerts`): 3 das últimas 10 respostas com delírio abrem um aviso em todo o painel. O que acontece depois está na D-152.
- **Reuniões**: quem conduz recebe os níveis e trata a causa; pode arquivar orientações antigas (`arquivar`).
- **Telas**: expressão e detalhes no Escritório; evolução de 14 dias em Desempenho.

### D-152 — Aviso de delírio com os casos, a causa e a correção a aprovar (19/12/2026)

Antes o aviso só podia ser fechado. Agora, ao abrir, ele pede uma análise (`DeliriumAnalysisJob` → `DeliriumDoctor`, fila `long`) ao supervisor que apontou os erros.

- **Análise:** o supervisor recebe os casos, o prompt publicado, as orientações ativas e o que já foi recusado. Devolve o diagnóstico, a causa, o erro e o certo de cada caso e até 3 correções.
- **Correções:** viram propostas em Gestão (`management_proposals.alert_id`), e só admin aprova. Tipos: `prompt` (troca de trechos), `modelo` (só com `sugerir_modelo`, D-150), `conhecimento`, `fluxo` e `orientacao` (retirar orientação errada; a causa pode ser a própria supervisão).
- **Troca de trechos (`PromptPatch`):** vale mesmo se outra parte do prompt mudou antes da aprovação; se o próprio trecho mudou, a proposta fica obsoleta. Pode alterar um trecho `[FIXO]`, com aviso na tela, porque uma pessoa aprova.
- **Fechamento:** o aviso fecha na última decisão ou com "Dispensar aviso" (as propostas pendentes seguem em Gestão). Com correção pendente ele não fecha sozinho. Depois de fechado por uma pessoa, só contam casos novos.
- **Nova análise:** substitui as correções pendentes da anterior. Uma análise sem resposta em 15 minutos aparece como falha e pode ser pedida de novo.
- **Tela:** `/alertas/{id}`. CPF, CNPJ, e-mail e telefone aparecem mascarados nas conversas.

### D-153 — Aviso de impedimento não depende do texto do agente (19/12/2026)

- **Problema:** numa fatura com Tarifa Social, o contexto dizia ao agente que o cliente já tinha sido avisado (não tinha). Ele deixou `mensagens` vazia, a validação recusou a saída e o cliente recebeu a mensagem de erro em vez do aviso.
- **Contexto:** agora separa "ainda não avisado, o sistema avisa neste turno" de "já avisado".
- **Garantia:** quando o aviso sai no turno (`ImpedimentGuard::noticeDue`), `mensagens` vazia é aceita. Se o agente falhar de vez (formato ou provedor), a mensagem padrão sai mesmo assim, com o evento `impedimento.sem_agente`.

### D-154 — Custo por conversa e por resposta (19/12/2026)

- **Onde:** Conversas (lista e detalhe), conversa de teste do agente e Simulador. `ConversationCosts` soma `llm_calls` na consulta, com a divisão agente, supervisão, leitura de arquivos e outros.
- **Resposta = turno:** com mais de uma mensagem no turno, o custo fica na última. A leitura de um arquivo entra na resposta à mensagem que o trouxe.
- **Preço:** `CostMeter` usa `model_prices` e, na falta, o preço do cadastro de modelos do painel. Antes, a leitura de arquivos ficava sem custo. Chamada sem preço aparece como aviso ao lado do valor.

### D-155 — Dados lidos dos arquivos na tela de Execuções (19/12/2026)

- **Quadro por arquivo** (`ExecutionFiles`, `FileReadings`), sempre aberto depois da leitura: tipo, dados extraídos com a certeza de cada um, o que não foi encontrado, conferências, qualidade, impedimentos e link para o arquivo. "Não usado" marca o dado lido que não entrou no atendimento.
- **Dados pessoais:** só aparecem para quem tem `can_reveal_pii`; para os demais saem mascarados.

### D-156 — Fatura sem conferência do CPF do titular; prazo dito uma vez só (19/12/2026)

- **CPF/CNPJ do titular na fatura** não tem mais os dígitos conferidos: há distribuidora que imprime o número escondido. O CPF do documento de identidade continua conferido.
- **Prazos na explicação:** 48 horas só no bloco do termo, 90 dias só no bloco dos boletos. A supervisão não pode cobrar uma informação que o roteiro deixa para o passo seguinte.

### D-157 — Webhook de entrada por equipe (19/12/2026)

- **O que é:** `POST /api/webhook/{token}` recebe mensagens e arquivos do sistema de chats e devolve a resposta do agente **na mesma chamada**. Liga e desliga por equipe em Configurações (padrão: desligado). Tabela `team_webhooks`, código em `app/Domain/Webhooks` e `app/Http/Api/Webhook`.
- **Segurança:** o chat só tem um campo de URL, então o segredo (48 caracteres) vai no endereço. No banco ficam o hash (busca) e o valor criptografado (o painel mostra o endereço). "Trocar endereço" invalida o anterior na hora. Conversas e mensagens levam o prefixo `wh-<id>`: uma equipe não alcança a conversa de outra.
- **Fluxo próprio:** `WorkflowRepository::versionFor()` usa o fluxo da equipe; as demais conversas seguem no fluxo ativo. Só aparecem fluxos publicados com um atendente da equipe, e um fluxo em uso por webhook ligado não pode ser arquivado.
- **Espera:** `wait_s` por equipe (padrão 90, máximo 120 s). Cada resposta sai uma vez só (`WebhookReplies`): mensagens juntadas no mesmo turno não a repetem, o reenvio da mesma mensagem a recebe de novo, e a que passou do tempo sai na próxima mensagem do cliente (até 24 h).
- **Entrada** (`ChatPayload`): JSON do sistema de chats. Cada item de `messages[]` (`id`, `type`, `body`, `media_url`, `sent_at`) vira uma mensagem; arquivos são baixados de `media_url` (S3 do chat, link assinado que abre sem senha). Se ele falhar ou vier vazio, de `media_url_original` (Meta), com o token opcional da equipe, que fica criptografado e só é enviado para `lookaside.fbsbx.com`. A conversa é `number.id` + `contact.wa_id`. Com `contact.ai_enabled = false` a mensagem entra só no histórico (`ia_desligada`). Itens sem texto nem arquivo são ignorados.
- **Resposta:** a mesma do n8n que o chat já lia: `[{"reply": "texto"}]`. Um item só; mais de uma mensagem vai separada por linha em branco, e imagem vai como link. Sem resposta: `[]`. O motivo sai no cabeçalho `Ane-Status` (`respondida`, `sem_resposta`, `processando`, `ia_desligada`).
- **Servidor:** cada espera ocupa um processo do PHP. Em desenvolvimento o `artisan serve` roda com 12 processos; em produção, FrankenPHP com 40 threads (até 80). O PHP do FrankenPHP conta `max_execution_time` (30 s) em tempo de relógio e matava a chamada aos 30 s, antes da resposta (o histórico ficava "sem desfecho"): o controller chama `set_time_limit(wait_s + 60)`.
- **Pendente:** conferir com um exemplo real de áudio.

### D-158 — Mensagens de voz (19/12/2026)

- **Como funciona:** o áudio é transcrito na fila `media` (`MediaPipeline::transcribe`) e o texto entra no conteúdo da própria mensagem, marcado com `[Áudio transcrito]` (`VoiceMessage`). Histórico, agentes, supervisão e painel leem como texto. Vale para webhook, API e simulador; o turno espera a transcrição como espera a leitura de um arquivo.
- **Modelo:** `gpt-transcribe` (`MODEL_TRANSCRIPTION`), US$ 0,0045 por minuto, com a mesma chave da leitura de arquivos. O custo sai da duração que a OpenAI informa e aparece em "arquivos". `whisper-1` e `gpt-4o-transcribe` serão desligados em 26/02/2027.
- **Cuidados:** e-mail ou número de documento ditado precisa ser confirmado por escrito; valor aproximado, nome e cidade são usados direto. Áudio sem fala, com defeito ou acima de 16 MB vira `[Áudio não entendido]`, e o agente pede para reenviar ou escrever.
- **Formatos:** ogg/opus, mp3, m4a, wav, flac e webm. Vídeo continua sem suporte.

### D-159 — Fatura boa com dado não lido: pergunta em vez de pedir outra (19/12/2026)

- **Problema:** numa conta impressa na hora, o nome saiu por cima do rótulo. O sistema não leu nome nem endereço, marcou "incompleto" e o agente pediu a fatura completa a quem já a tinha enviado.
- **Leitura parcial:** se a foto é boa, recente e com o valor lido, e só faltou (ou ficou incerto) `titular_nome` ou `endereco`, a fatura é aceita com `validacoes.fatura.a_confirmar`, e o agente recebe `situacao: leitura_parcial` com o que perguntar. Outro campo obrigatório faltando continua "incompleto": dado técnico não se pergunta ao cliente.
- **Leitura:** a instrução explica texto impresso sobre o rótulo, e a segunda leitura de foto leva também a parte de cima ampliada. `pipeline_version` 5: arquivo reenviado é lido de novo.
- **Nome nunca é sugerido:** o modelo chuta nome coberto (com certeza baixa); o agente pergunta aberto. Endereço incerto é mostrado para confirmar. O que faltar fica em `core.fatura_a_confirmar` e é lembrado ao agente até ser respondido.
- **Conta nova:** dado incerto da fatura nova não é aplicado, e o da conta anterior é apagado.
- **Supervisão:** é avisada de que falha de leitura não é defeito do arquivo.

### D-160 — PDF com senha: causa visível para a supervisão e abertura com a senha do cliente (19/12/2026)

- **Problema:** o sistema reconheceu o PDF com senha e contou ao agente, mas o supervisor via só "desconhecido (rejeitado)" e deu bronca por uma resposta certa. Agora recebe a causa de toda recusa.
- **Atendimento:** o agente pede uma cópia sem senha ou a senha na conversa.
- **Abertura** (`PasswordedFiles`): antes de rodar o turno, o texto do cliente é testado como senha dos PDFs fechados da conversa (até 30 tentativas; CPF/CNPJ também pelos primeiros dígitos). Se abrir, a versão sem senha vira anexo da mensagem que trouxe a senha (`duplicate_of` = o fechado) e o turno espera a leitura. Vale também a senha enviada junto do arquivo ou logo antes.
- **Cuidados:** a senha não é gravada fora da própria mensagem (criptografada no banco) nem vai para o log. Precisa do `qpdf` na imagem, incluído também na de produção.

### D-161 — Especialista em modelos (20/12/2026)

Novo nível dos agentes de supervisão, ao lado de supervisor e gerente: **especialista em modelos** (`settings.nivel = especialista_modelos`). Não entra em fluxo, não revisa turnos e não tem equipe: confere o modelo de **todos** os agentes ativos (atendimento, supervisores, gerentes e ele mesmo).

- **Configuração:** `relatorio` é a frequência (`diario`, `semanal`, `desligado`) e `sugerir_modelo` libera as propostas de troca. `supervisiona` fica vazio. Nasce com as instruções de `agentes.instrucoes_especialista_modelos.md`, sem ferramentas, e o prompt é gerado por `agentes.gerador_prompt_especialista_modelos.md`. Não troca de nível (nem vira supervisor, nem o contrário).
- **Quando roda:** `ane:gestao:relatorios` (de hora em hora) enfileira `ModelExpertRunJob` (fila `long`) quando a verificação do período está devida; ou "Verificar modelos agora" no cartão do agente (`POST /agentes/{id}/relatorio`, com pedido opcional).
- **Conferência do sistema** (`ModelChecks`, sem modelo de IA): sem modelo, modelo inexistente, desabilitado ou que sumiu do provedor, conexão com erro, Claude Code em produção, ferramentas que o modelo não aceita (grave); sem saída estruturada, esforço ignorado, teto de saída acima do modelo, prompt maior que metade do contexto, contingência inutilizável ou sem as ferramentas (atenção); pelo uso do período em `llm_calls`, taxa de erro (≥ 5% atenção, ≥ 20% grave, com pelo menos 5 chamadas), respostas no teto de tokens e chamadas que foram para a contingência. Sem preço, sem contingência e contingência na mesma conexão são só informação.
- **Julgamento do especialista** (`ModelExpert`, `ModelExpertContract`): recebe a conferência, o uso e os modelos habilitados com preço e capacidades (`m1`, `m2`…), e devolve relatório, avaliação por agente (`ok`/`atencao`/`grave`, só pode agravar a do sistema) e propostas de troca.
- **Propostas:** passam por `ProposalFactory` (tipo `modelo`) e, além disso, são descartadas se o modelo proposto tiver problema grave para o agente, se já houver troca pendente para ele, se o mesmo modelo foi recusado nos últimos 30 dias ou se houve troca nos últimos 3 dias (as duas últimas regras não valem num pedido manual). Aprovação em Gestão, como as demais.
- **Onde aparece:** Gestão → Relatórios (`management_reports` com `manager_id` = especialista; `stats.verificacao` traz a conferência por agente e `stats.resumo` a contagem). Se o modelo do próprio especialista falhar ou estiver desabilitado, o relatório fica como falhou, mas a conferência do sistema é guardada. Custo em `gestao:<chave>`. No Escritório, fica na sala da gerência.

### D-162 — Distribuição dos clientes entre os atendentes da equipe (21/12/2026)

Quando chegam vários clientes pelo webhook de uma equipe, cada cliente novo é dado a um atendente da equipe. Configuração em **Configurações → Distribuição de clientes** (`/painel/{tenant}/configuracoes/distribuicao`, só admin; também há link na seção de webhooks).

- **Regra (decidida com o dono):** vai para o **menos ocupado**; no empate, quem recebeu cliente há mais tempo (os empates se revezam), depois o nome. O cliente fica **sempre com o mesmo atendente**. **Sem limite por atendente e sem fila de espera**: se todos estão cheios, entra no menos ocupado.
- **Ocupado:** conversa atribuída ao atendente, em andamento ou aguardando o cliente, com mensagem dentro da janela da equipe (`distribution_window_h`, padrão 24 h, editável na tela). Conversa encerrada ou parada há mais tempo não pesa.
- **Quem participa:** os atendentes da equipe (os que o supervisor supervisiona) presentes no fluxo do webhook. **Pausar** um atendente (`distribution_paused`) o tira dos clientes novos; quem já era dele continua com ele.
- **Dados:** `team_webhooks.distribution_enabled|distribution_paused|distribution_window_h` e a tabela `conversation_assignments` (uma linha por conversa, `unique(conversation_id)`).
- **Quando decide:** no início do turno (`GraphRunner::start`), só para conversa sem responsável e sem atribuição. Conversas que já tinham responsável antes de ligar a distribuição não mudam de atendente.
- **Como entra no fluxo:** a troca acontece no **primeiro nó de agente do turno**, e não no gatilho, para o cliente continuar passando pelos nós de mídia e conhecimento que vêm antes. O atendente escolhido assume no lugar do atendente de entrada do fluxo, **só se este for da equipe** (um agente de triagem fora da equipe não é trocado). O evento `distribution.assigned` fica na execução.
- **Rajada:** a escolha roda sob `lockForUpdate` da linha do webhook, uma por vez, e cada uma já enxerga as anteriores (teste com 12 processos reais em `tests/Concurrency`: 4 a 4 entre 3 atendentes; sem a trava, um atendente recebe todos).
- **Fora do escopo:** conversas do simulador, do teste de agente e `shadow` não passam pela distribuição. Só vale para webhooks de equipe.

### D-163 — Clientes: tudo que cada cliente enviou, numa página só (21/12/2026)

Página **Atendimento → Clientes** (`/painel/{tenant}/clientes`) com a lista dos clientes reais (fora simulador e modo sombra) e a **ficha** de cada um (`/clientes/{id}`). Não cria tabela: junta o que já existia (`conversation_state`, `message_attachments`, `media_analyses`, `messages`, `state_events`).

- **Lista:** nome (o que o agente guardou em `nome_cliente`/`nome`/`titular`…, senão o nome do chat), telefone (do fim da chave da conversa), status, etapa, atendente (a atribuição da distribuição, senão o `agente_responsavel`), quantos dados e quantos arquivos. Filtros: status, etapa, atendente, só com arquivos.
- **Busca:** por telefone/chave no banco e, **em memória**, pelos dados guardados e pelo nome do chat dos 3000 clientes mais recentes (esses dados são criptografados no banco, então não dá para filtrar por SQL). Ignora acento e caixa; com 4 dígitos ou mais acha CPF/telefone com ou sem pontuação.
- **Ficha:** abas **Dados** (campos do fluxo preenchidos com origem, confiança e data; os que faltam; contato e atendimento; notas do agente), **Arquivos** (galeria; clique amplia; baixar o original; embaixo de cada arquivo, o que o agente leu — tipo, campos, confiança, problemas e se foi guardado), **Mensagens** e **Histórico** (cada mudança de dado: era, passou a ser, origem, motivo).
- **Dados pessoais sempre visíveis, para todos os papéis** (decisão do dono, ao contrário de Conversas, que mascara). O download de arquivo exige URL assinada de 5 minutos do mesmo usuário e fica na auditoria (`preview_file`, motivo `download`).
- **CSV:** `GET /clientes/exportar` (mesmos filtros, até 5000 clientes, limite de 10 por minuto): telefone, nome, nome no chat, status, etapa, atendente, nº de arquivos, datas e **uma coluna por dado guardado** (campos do fluxo ativo e os que o agente guardou fora dele). Células que começam com `= + - @` ganham apóstrofo contra injeção de fórmula; BOM para o Excel.
- **Nome do chat:** `ChatPayload` passa a guardar `contact.name` e `number.label` no `caller_context` das mensagens (`nome_contato`, `numero_atendimento`). Vale só para mensagens que chegarem depois; as antigas ficam sem.

### D-164 — Imagem do agente e instruções saem pela API da Meta (21/12/2026)

A resposta do webhook só tem `reply` (texto), então a imagem de exemplo (nó Transformar → `imagem`) chegava ao cliente como **link**. O n8n enviava a imagem direto pela API oficial da Meta e depois avisava o agregador de chats; o Ane passa a fazer o mesmo (`WhatsAppSender`, `SendWhatsAppRepliesJob`).

- **Liga por equipe** em Configurações → Webhooks → "Enviar imagem e instruções pelo WhatsApp" (`team_webhooks.send_images`, padrão desligado; exige o token da Meta da equipe, o mesmo do n8n "META API OFICIAL", que também baixa arquivos).
- **Ordem (decidida com o dono):** mensagem → imagem → mensagem de instrução. O texto que vem **antes** da primeira imagem segue em `reply` (o chat envia). A imagem e **tudo que vem depois** saem pela Meta, em ordem, num job na fila `deliveries` que começa `ane.webhook.outbound_delay_s` (3 s) depois da resposta, para o chat enviar o texto primeiro; entre as mensagens espera o `delay_ms` do fluxo (0,6 a 4 s).
- **Envio:** `POST graph.facebook.com/v21.0/{number.phone_number_id}/messages`, `type: image` (link assinado) ou `type: text`; destinatário `contact.wa_id`. Os dois vêm do payload da chamada que recebeu a resposta.
- **Aviso ao agregador, sem autenticação:** depois de cada envio, `POST` em `outbound_log_url` com `phone_number_id`, `to`, `wamid`, `type` e `media_link` (imagem) ou `body` (texto), mais `sent_by` (`outbound_sent_by`, padrão `ane`; no n8n era `cobranca`). **O formato do aviso de texto (`body`) é suposição** baseada no do aviso de imagem; conferir no agregador. Falha no aviso só vai para o log.
- **Falhas:** se a fila estiver fora do ar na hora de enfileirar, tudo segue na resposta (imagem como link). Depois de enfileirado, uma recusa da Meta (token vencido, janela de 24 h fechada…) vai para o log e o job continua com as demais mensagens; ele não tem nova tentativa (repetir duplicaria mensagens), e a imagem recusada não volta como link.
- **Limite de tempo:** ver D-157 (`set_time_limit` no webhook).

### Follow-up de leads (22/12/2026)

Configurações → Follow-up de leads, por equipe, **desligado por padrão**. A cada 10 minutos (`ane:follow-up`) quem parou de responder e não está em etapa encerrada entra numa sequência de até 5 contatos (padrão: dias 1, 3, 6, 10 e 15), de segunda a sábado, em horário comercial (`ANE_FOLLOW_UP_TIMEZONE`), no máximo `ANE_FOLLOW_UP_PER_RUN` por equipe a cada ciclo. Depois do primeiro contato enviado, o agente escolhido atende a conversa no lugar do atendente. Texto livre só até 24 h da última mensagem do cliente (regra da Meta); depois, só com o modelo aprovado configurado para aquele contato. O contato é contado antes do envio, para uma queda nunca repetir mensagem. Precisa do token da Meta no webhook. Áudio e ligação ficam fora.

### D-165 — Escolha de quem lê imagens, PDFs e áudios (23/12/2026)

- **Configurações → Leitura de imagens, arquivos e áudios**, por empresa. Sem escolha, vale o padrão do servidor (OpenAI).
- **Imagens e PDFs** (nó Mídia: classificação e extração): qualquer modelo habilitado que leia imagens, inclusive o Claude do plano. O Claude Code passou a receber imagens (`--input-format stream-json`); a migration liga a capacidade nos modelos já sincronizados. A base de conhecimento continua com a escolha por envio (D-128), que agora lista os modelos do plano.
- **Áudio:** conexão OpenAI ou compatível, mais o nome do modelo. **O plano do Claude não transcreve:** os modelos Claude só recebem texto e imagem. O custo só é calculado para o modelo padrão na OpenAI.
- **Sem queda silenciosa:** se o modelo escolhido falhar ou deixar de valer, a leitura falha; não volta para a OpenAI.
- **Limite do plano:** uma chamada por vez, junto com os agentes; com muito volume, leituras esperam ou tentam de novo.

### D-166 — Propaganda de Tarifa Social não é benefício (23/12/2026)

Uma conta EDP B1 Residencial, sem item de desconto, foi recusada como Tarifa Social por causa do banner de propaganda na página 2. Agora a instrução de `baixa_renda` na extração (qualquer que seja a descrição no nó Mídia) pede só o que mostra o benefício ativo, e `DocumentImpediments::isLowIncome` ignora frases de convite ou aviso. `pipeline_version` 6: arquivos reenviados são lidos de novo.

### D-167 — Assistente lê conversas e extrações (23/12/2026)

Pedido do usuário, com as escolhas dele: só texto e extrações (sem abrir imagens e PDFs), busca por nome ou telefone com lista, e o histórico guardado como o resto do chat.

- **Ferramentas:** `buscar_conversas` (período, só recusados) e `ver_conversa` (60 mensagens, dados guardados, arquivos e campos de cada página, impedimentos). Só leitura, só admin.
- **Máscara** (`SensitiveData`): CPF, CNPJ, RG, CNH, telefone, e-mail e qualquer sequência de 9 dígitos ou mais. Nome e endereço vão inteiros.
- **Auditoria:** cada busca e leitura grava `assistant_read`.
- **Atenção (LGPD):** o que foi lido fica em `assistant_messages` sem criptografia (as mensagens originais são criptografadas) e não é apagado junto com a conversa: apague o chat do assistente.

### D-168 — Endereço com baixa confiança (23/12/2026)

Em PDF com texto, o endereço saía com metade da confiança (ex.: 47% em vez de 94%) e era perguntado ao cliente: o modelo junta as linhas com vírgulas e a conferência com o texto do PDF (fator 0,5) exigia o trecho igual. Agora confere trecho por trecho, sem a pontuação, por palavras inteiras. O ViaCEP não foi integrado: não era a causa e ele não confirma o número da casa.

### D-169 — Revisão com 278 faturas reais (23/12/2026)

As faturas passaram pelo `MediaPipeline` (Claude Haiku do plano, sem fluxo configurado). Erros achados e corrigidos:

- **Recusas indevidas por Tarifa Social:** aviso de saída da Baixa Renda; frase da lei pré-impressa (CEEE) em conta Residencial Normal; item inventado pelo modelo. Quando a classe lida não comprova o benefício, uma segunda leitura precisa achá-lo de novo.
- **Energia solar aceita indevidamente:** "Energia compensada GD I / SCEE" agora entra em `energia_injetada_kwh`. Com 0 kWh no mês, a conta segue elegível.
- **Confiança rebaixada sem motivo:** total sem ponto de milhar, distribuidora (vem do logotipo) e aviso de débito (montado de vários trechos).
- **PDF "com reflexo":** página branca estourava a métrica; agora o modelo precisa ver o reflexo.
- **Foto "cortada" sem perda:** sem obrigatórios no fluxo, a fatura com titular, distribuidora, valor e vencimento lidos por inteiro não é recusada pelo corte.
- **Classe basta para a Tarifa Social:** "RESIDENCIAL / Tarifa Social" na classe recusa mesmo com o campo próprio vazio.
- **Modelo de leitura:** nas mesmas 278 faturas, o Sonnet deixou 103 campos com confiança baixa, contra 244 do Haiku. Use Sonnet (ou melhor) em Configurações → modelos de leitura.

### D-170 — Envio das adesões ao Bitrix24 (24/12/2026)

Pedido do usuário, a partir do "Passo a Passo de como enviar DEAL no Bitrix24" e do deal 16110 como modelo.

- **Nó "Enviar ao Bitrix24"** (`bitrix`): só marca o envio. Ele é registrado no commit do turno (`bitrix_exports`, um por conversa) e roda na fila, sem fazer o cliente esperar. Simulador, reexecução de teste e modo sombra nunca enviam. Com a integração desligada, o nó não faz nada e a conversa **não** é enviada depois.
- **Configuração** (Configurações → Bitrix24, só admin): pipeline, fase, fonte, responsável, prefixo do nome e quem avisar. Desligada por padrão. O "Criado por" é o dono do webhook: o campo é somente leitura no Bitrix.
- **Webhook:** só no `.env` (`ANE_BITRIX_WEBHOOK_URL`), nunca no código, no banco, na tela ou nos logs. Só é aceito endereço `*.bitrix24.*`. Trocar exige reiniciar os processos.
- **Histórico** (Configurações → Bitrix24 → Ver histórico, só admin): um registro por conversa, com os dados enviados (cifrados no banco) e o resultado de cada passo e tentativa (`bitrix_export_events`). Filtra por situação, telefone e número do deal ou do contato.
- **Ordem** (`BitrixExporter`): contato → `crm.deal.add` → `crm.item.update` com o ID do deal (fatura e documento em base64) → `crm.deal.contact.add` → `im.notify.system.add`. O aviso é o último e diz o que falta preencher.
- **Listas:** o Bitrix só aceita o ID da opção. As opções são lidas de `crm.deal.fields` a cada envio, e o `OptionMatcher` acha a certa. Na dúvida (ex.: "Sorocaba", que tem I e II), o campo fica vazio e vai no aviso.
- **Contato:** reaproveita o de mesmo telefone ou e-mail **e** mesmo nome, sem alterar nada; telefone igual com outro nome é parente e gera contato novo.
- **Sem duplicar:** cada passo feito fica gravado, e a nova tentativa (30 s, 2, 10 e 30 min) continua dali. Contato e deal levam `ORIGINATOR_ID = ANE` e `ORIGIN_ID` = id do envio, para achar o que foi criado quando a resposta se perde. `ane:sweep-bitrix` retoma jobs perdidos; o que falhou de vez tem "Reenviar" na tela.
- **API:** métodos da versão anterior à REST 3.0, os mesmos do documento. Estão marcados como obsoletos, mas funcionam junto com a nova.
- **Códigos dos campos** (`UF_CRM_…`): fixos no `DealMapper`, próprios do Bitrix da Poupe Energia.

### D-171 — Limite de tempo da memória dos agentes (24/12/2026)

Pedido do usuário. Configurações → Memória dos agentes (`memoria.dias` nas configurações da empresa; vazio = sem limite, o padrão).

- **O que muda:** mensagens e notas mais antigas que o prazo não entram no contexto dos agentes, do follow-up nem da revisão dos supervisores (que veem a mesma janela que o agente viu).
- **O que não muda:** nada é apagado. A conversa continua no painel; etapa, dados e arquivos do cliente continuam valendo. O agente é avisado de que há mensagens antigas fora da vista, para não tratar o cliente como primeiro contato.
- O limite de `historico.interacoes` continua valendo junto: vale o que cortar primeiro.

### D-172 — Fluxo vai para produção com o código (24/12/2026)

Pedido do usuário. O fluxo fica no banco, e restaurar o banco local em produção apagaria as conversas de lá. Agora o fluxo "Análise de arquivos" está em `flows/analise-de-arquivos.json`, com os agentes pela chave, e o `ane:workflow:import` o publica como nova versão no deploy (passo a passo em [`OPERACAO.md`](OPERACAO.md)).

- O arquivo traz a assinatura das versões anteriores. Se o fluxo do servidor não for nenhuma delas, alguém o alterou no painel, e o comando para sem mudar nada.
- A configuração do Bitrix24 (sem o webhook) vai junto só se o servidor ainda não tiver uma. O envio só liga com `--ligar-bitrix`.
- As imagens que o fluxo envia vão em `flows/imagens` e são instaladas quando faltam no servidor.
- Não leva agentes nem base de conhecimento: precisam já existir no servidor (o comando confere os agentes).
