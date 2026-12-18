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
- o processo roda num diretório vazio, com `--tools=`, `--setting-sources ""` e `--strict-mcp-config`, e sem nenhuma variável `ANTHROPIC_*` (no `-p` uma chave de API teria prioridade e cobraria por token);
- uma chamada por vez (trava `ane:claude-code` no cache), para não estourar o limite do plano;
- ferramentas pelo schema de saída: o modelo responde `{"acao":"ferramenta",...}` ou `{"acao":"responder","resposta":...}`; sem imagens, sem raciocínio ao vivo (o texto aparece de uma vez); custo registrado como 0.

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
- **Ferramentas:** `listar_agentes`, `ver_agente`, `listar_modelos`, `criar_agente`, `editar_agente`, `ver_fluxo`, `salvar_fluxo`, `buscar_base` e `pedir_confirmacao`. Ele age com as permissões de quem pediu; toda mudança vai para a auditoria com motivo `assistente`.
- **Regra de aprovação mantida:** o assistente muda só rascunhos (agentes e fluxos, inclusive o rascunho do fluxo ativo). Publicar agente, publicar fluxo e publicar e ativar fluxo viram um cartão no chat com **Confirmar** e **Descartar**. Na mensagem seguinte, o modelo recebe a decisão como evento.
- **Execução** (`AssistantRunJob`): em segundo plano, até 20 rodadas de ferramenta por mensagem. Cada passo é gravado (`assistant_messages`) e a tela consulta o estado a cada 1,5 s. Uma conversa trabalha numa mensagem por vez.
- **Fila `long`** (conexão `redis-long`, `retry_after` de 2000 s, supervisor do Horizon com timeout de 1800 s) para o assistente, os gerentes e as revisões dos supervisores. Na `default`, `retry_after` de 200 s faria um job longo rodar duas vezes.

### D-126 — Anexos na aba Conversa do agente (17/12/2026)

Pedido do usuário: anexar arquivos na conversa de teste do agente.

- **Formatos:** imagem (JPG, PNG, WEBP, HEIC) ou PDF, um por mensagem, com o mesmo limite de upload da mídia. O texto da mensagem fica opcional quando há anexo.
- **Conversão** (`TestAttachments`): o arquivo vira JPEG sem metadados (lado maior de 1600 px). Do PDF, as 5 primeiras páginas viram imagem a 120 dpi e a camada de texto vai junto, até 30 mil caracteres.
- **Ao modelo:** os 3 anexos mais recentes vão como imagem, se o modelo lê imagens (capacidade "Imagens"). Todo anexo leva uma etiqueta ("[Anexo do cliente: …]") e, no PDF, o texto extraído. Um modelo sem leitura de imagem recebe só a etiqueta e o texto do PDF. O Claude Code não recebe imagens.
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
- **Um arquivo por requisição** (`POST conhecimento/lote`, JSON), na ordem, com o andamento de cada arquivo na tela. Assim o limite de envio (`post_max_size` de 25 MB, `client_max_body_size` do nginx) vale por arquivo e não pelo lote inteiro. Um erro num arquivo não para os outros. São até 50 arquivos por lote, com até 20 MB cada (`ane.knowledge.max_file_bytes`, igual ao `upload_max_filesize` do `docker/php.ini`).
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
