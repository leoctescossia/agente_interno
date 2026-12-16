> **Obsoleto (16/12/2026):** o motor de fluxo YAML foi removido na fase D da plataforma de agentes (D-95, D-103). O fluxo agora é um grafo de agentes: veja [`AGENTES.md`](AGENTES.md). Este documento fica como histórico.

# Formato do fluxo (schema_version 1)

Guia de referência para escrever o arquivo `flows/<nome>.yaml` que o motor executa. O schema formal está em [`resources/schemas/flow.v1.json`](../resources/schemas/flow.v1.json), e um exemplo completo (neutro, só para testes) em [`tests/Fixtures/flows/fixture_neutro.yaml`](../tests/Fixtures/flows/fixture_neutro.yaml).

```sh
php artisan ane:flow:validate flows/meu_fluxo.yaml                       # valida sem gravar
php artisan ane:flow:import <tenant> flows/meu_fluxo.yaml [--publish]     # nova versão (rascunho ou publicada)
php artisan ane:flow:publish <tenant> <fluxo> <número>                    # publica, ou faz rollback para uma versão anterior
php artisan ane:flow:migrate <tenant> <fluxo> <de> <para> --map=antiga:nova [--dry-run]
```

- Conversas **novas** usam a versão publicada. Conversas **em andamento** ficam na versão em que começaram, salvo migração explícita.
- Um fluxo que não compila não pode ser importado nem publicado. A publicação recompila com os templates atuais do banco.
- O tenant escolhe o fluxo por `settings.fluxo` (nome). Se o tenant tiver um único fluxo, ele é usado.

## Estrutura

```yaml
schema_version: 1
fluxo: nome_do_fluxo           # a-z, 0-9, _
etapa_inicial: <id>
dados_schema: { type: object, properties: { <campo>: { type, x-pii?, x-validador?, enum?, maxLength?, minimum?, maximum? } } }
documentos: { identidade, fatura_energia, conferencia_nome }   # ver "Mídia"
parametros: { <chave>: { tipo, padrao, descricao? } }
usar_gatilhos_padrao: true     # gatilho do núcleo: pedido_humano → handoff (desligue com false)
gatilhos_globais: [ { quando, acao } ]
problemas_midia: { <problema>|padrao: { template, handoff_apos? } }   # ver "Mídia"
templates: { <chave>: "texto" | { texto, modo?, obrigatorios? } }
etapas: [ ... ]
```

### Campos (`dados_schema`)

| Propriedade | Efeito |
|---|---|
| `type` | `string`, `number`, `integer`, `boolean` |
| `x-validador` | `cpf` (dígitos verificadores; grava só os dígitos), `email`, `telefone` (grava em E.164), `data` (grava `AAAA-MM-DD`) |
| `x-pii` | Mascarado na API e nos logs. Campos sem a marca **também** são mascarados por padrão; use `x-pii: false` para expor |
| `enum`, `maxLength`, `minimum`, `maximum` | Validação do valor |

Valor inválido não é gravado e gera o evento `dado_invalido`.

### Etapas

| Campo | Padrão | Semântica |
|---|---|---|
| `id`, `titulo` | — | `id` estável (usado na migração entre versões) |
| `mensagem` | — | `{ template, modo: exato\|adaptavel, variaveis: { nome: <expressão> } }` |
| `espera_resposta` | `true` | `false` → emite a mensagem e segue para a primeira transição verdadeira no mesmo turno |
| `respostas_esperadas` | `[]` (todas) | Classes aceitas como resposta. Outra classe → esclarecimento e conta tentativa |
| `campos_esperados` | `[]` | Orienta o interpretador (Fase 4) |
| `transicoes` | `[]` | `[{ para, quando?, mensagem? }]` em ordem; vence a primeira verdadeira. Sem `quando` = incondicional. `mensagem` substitui a da etapa de destino |
| `condicao_entrada` | — | Se falsa, a transição para esta etapa é recusada e o motor tenta a próxima |
| `bloqueios` | `[]` | `[{ quando, template, variaveis? }]`: impedem a conclusão e respondem com o template |
| `ao_entrar`, `ao_concluir` | `[]` | Ações (ver abaixo) |
| `max_tentativas`, `ao_estourar_tentativas` | — | Ação executada quando o número de tentativas sem avanço chega ao máximo |
| `etapa_retorno` | a própria | Para onde voltar depois de responder uma dúvida |
| `pular_se_satisfeita` | `true` | Ao entrar, se alguma transição já é verdadeira pelo estado (dado dado antes), a pergunta não é feita |
| `permite_solicitar_midia`, `aceita_midia_fora_de_etapa` | `[]`, `true` | Usados pelo validador de saída (Fase 4) e pela mídia (Fase 5) |

### Ações

| `tipo` | Campos | Onde |
|---|---|---|
| `set` | `campo`, `valor` **ou** `valor_expr` | todas |
| `status` | `valor`: `em_andamento`, `aguardando_cliente`, `encerrada` | todas |
| `handoff` | `motivo`, `template?`, `variaveis?` | todas |
| `calcular` | `calculadora`, `argumentos: [expressões]`, `campo` | todas |
| `emitir_evento` | `nome` (aparece em `eventos`) | todas |
| `ir_para` | `etapa` | gatilhos e `ao_estourar_tentativas` |
| `mensagem` | `template`, `variaveis?`, `continuar?` (padrão `false`: encerra o turno) | gatilhos e `ao_estourar_tentativas` |

`set` e `calcular` gravam com fonte `externo` e não passam pela matriz de sobrescrita (o fluxo é dono desses campos).

### Templates

- Sintaxe: `{{ variavel }}` e `{{ variavel | filtro }}`. Filtros: `primeiro_nome`, `maiusculas`, `minusculas`, `titulo`, `moeda` (R$), `data` (dd/mm/aaaa).
- `modo: exato` é enviado literalmente. `adaptavel` pode ser reescrito pelo LLM (Fase 4); até lá sai como está. `obrigatorios`: trechos que o LLM não pode remover.
- `<chave>.curto`: versão curta usada quando a pergunta é repetida.
- Templates exigidos pelo núcleo: `esclarecimento` (recebe `pergunta`), `sem_base`, `contingencia`. Opcionais: `retomar_etapa` (`pergunta`), `transferindo`.
- Os templates do arquivo viram versões em `message_templates` (editáveis no painel). Sem mudança de texto, a versão não muda.

## Expressões

Symfony ExpressionLanguage restrita: `==`, `!=`, `<`, `>=`, `and`, `or`, `not`, `in`, `matches`, `? :`, `??`, aritmética e textos entre aspas.

| Variável | Conteúdo |
|---|---|
| `interpretacao` | `classe`, `confianca`, `intencoes` (lista de classes adicionais), `responde_pergunta_pendente`, `campos` (campo → valor), `sinais.frustracao`, `sinais.tentativa_extrair_instrucoes` |
| `dados.<campo>` | `valor`, `fonte` (`confirmado`, `inferido`, `documento`, `externo` ou nulo), `confianca` |
| `estado` | `etapa`, `tentativas` (da etapa atual), `tempo_inativo` (segundos desde a mensagem anterior do cliente, ou nulo), `status`, `primeiro_turno`, `aguardando_resposta` |
| `midia` | Registro de documentos da conversa (ver "Mídia") e `midia.ultimo` (tipo, lado e problemas do último arquivo deste turno) |
| `eventos` | Lista de eventos do turno: `divergencia`, `dado_invalido`, os de mídia (ver "Mídia") e os emitidos por ações |

Funções: `param('chave')`, `calc('nome', ...)`, `len(x)`, `contains(texto_ou_lista, x)`, `days_between(a, b)`, `now()`.

Regras verificadas na compilação: só essas variáveis e funções; nada de chamada de método; `param`/`calc` com nome literal; `dados.<campo>` declarado; `estado.<campo>` existente; parâmetros declarados; calculadoras registradas. **Na execução, erro de avaliação é tratado como falso** e registrado no rastro do turno: nunca autoriza um avanço.

## Parâmetros

Valor final = padrão do núcleo → `padrao` do fluxo → valor do tenant → valor do tenant para o fluxo (tabela `flow_parameters`, editável no painel). Parâmetros do núcleo:

| Chave | Padrão | Uso |
|---|---|---|
| `interpretacao.confianca_minima` | 0.7 | Abaixo disso: esclarecimento, nenhum dado gravado |
| `fluxo.avancar_com_duvida` | false | Resposta + dúvida na mesma fala avança no mesmo turno? (Q13) |
| `fluxo.max_encadeamento` | 5 | Etapas encadeadas num turno antes de transferir (`erro_fluxo`) |
| `saida.max_mensagens` | 2 | Mensagens por resposta (as excedentes são unidas) |
| `saida.delay_base_ms`, `saida.ms_por_caractere`, `saida.delay_min_ms`, `saida.delay_max_ms` | 800, 25, 600, 4000 | `delay_ms` sugerido |
| `conhecimento.k`, `conhecimento.limiar_similaridade` | 4, 0.45 | Trechos consultados por dúvida e similaridade mínima (abaixo dela: template `sem_base`) |
| `conhecimento.categorias` | nulo (todas) | Lista de categorias consultadas (ex.: `[faq, "playbook:objecoes"]`) |
| `conhecimento.sem_base_acao` | `responder` | `responder` (template `sem_base`) ou `handoff` |
| `ferramentas.max_por_turno` | 3 | Limite de chamadas de ferramenta por turno |

## Ordem de decisão em um turno

1. Campos extraídos → estado (validação + matriz de sobrescrita; com confiança baixa nada é gravado).
2. Gatilhos globais, em ordem (o padrão `pedido_humano` vem por último).
3. Conversa nova → entra na `etapa_inicial` (se a primeira fala for dúvida, ela é respondida antes).
4. Confiança < `interpretacao.confianca_minima` → esclarecimento.
5. `duvida`, `objecao`, `fora_de_contexto` → resposta de conhecimento + repetição da pergunta; a etapa não muda.
6. Classe fora de `respostas_esperadas` → esclarecimento (conta tentativa).
7. Resposta acompanhada de dúvida → grava, responde e retoma (ou avança, com `fluxo.avancar_com_duvida`).
8. Bloqueios → 9. Transições → 10. Sem transição: conta tentativa e repete a pergunta.

A transição sugerida pelo LLM nunca decide: ela é comparada com a escolhida e, se divergir, fica registrada no rastro do turno.

## Mídia

A análise de cada arquivo roda na fila `media`; o resultado é aplicado no turno seguinte à análise (nunca altera o estado sozinho). Detalhe técnico: [`RESPOSTAS_E_ANALISES.md`](RESPOSTAS_E_ANALISES.md), Parte B.

```yaml
documentos:
  identidade:
    lados_obrigatorios: [frente, verso]     # padrão
    campos: [nome, cpf]                     # minimização: só estes são pedidos ao modelo (padrão: todos)
    campos_dados: { cpf: cpf }              # campo extraído → campo de dados (fonte `documento`)
  fatura_energia:
    campos_obrigatorios: [titular_nome, unidade_consumidora, mes_referencia]
    campos_dados: { titular_nome: titular_fatura }
  conferencia_nome: { campo_cliente: nome_cliente }

problemas_midia:                            # sem mapeamento, o problema só vira evento
  padrao: { template: midia_problema, handoff_apos: 3 }   # problemas bloqueantes sem regra própria
  cortado: { template: midia_cortada }
  tipo_inesperado: { template: midia_tipo_inesperado }
```

- Templates de `problemas_midia` recebem a variável `problema` (texto amigável, ex.: "a foto ficou desfocada"). Problema mapeado preserva a etapa e conta em `midia_reenvios`; com `handoff_apos`, transfere ao atingir o número.
- Campos extraídos (identidade): `tipo`, `lado`, `nome`, `cpf`, `numero_documento`, `validade`. Fatura: `titular_nome`, `titular_documento`, `distribuidora`, `unidade_consumidora`, `endereco`, `classe`, `grupo_subgrupo`, `mes_referencia`, `vencimento`, `valor_total`, `consumo_kwh`, `energia_injetada_kwh`, `creditos`, `indicacao_debito`. A lista é extensível (`extraction_schemas`).

| Variável | Conteúdo |
|---|---|
| `midia.identidade` | `frente_recebida`, `verso_recebido`, `completo` (conforme `lados_obrigatorios`), `cpf_valido`, `vencido`, `subtipo` (cnh/rg/cin/outro) |
| `midia.fatura_energia` | `recebida`, `valida`, `motivos` (ex.: `campo_ausente:mes_referencia`, `fatura_antiga`, `problema:desfocado`) |
| `midia.conferencia_nome` | `resultado` (`igual`, `provavelmente_igual`, `diferente`), `pontuacao` |
| `midia.ultimo` | `tipo`, `lado`, `problemas` do último arquivo deste turno |

Eventos de mídia: `documento_recebido`, `midia_problema`, `tipo_inesperado`, `midia_fora_de_etapa`, `midia_ignorada`, `lado_faltando`, `lado_desconhecido`, `documentos_diferentes`, `documento_vencido`, `fatura_valida`, `fatura_invalida`, `conferencia_nome`, `nome_igual`, `nome_provavelmente_igual`, `nome_diferente`, `duplicado`, `falha_analise_midia` (o núcleo transfere com motivo `falha_midia`, salvo `usar_gatilhos_padrao: false`).

Problemas: `ilegivel`, `cortado`, `desfocado`, `reflexo`, `escuro`, `incompleto`, `baixa_confianca`, `arquivo_corrompido`, `protegido_por_senha`, `formato_nao_suportado`, `muito_grande` (bloqueantes) e `tipo_inesperado`, `lado_faltando`, `duplicado` (contextuais).

Parâmetros de mídia (editáveis): `midia.classificacao_confianca_min` (0.6), `midia.campo_confianca_min` (0.7), `midia.max_passadas` (1), `midia.fator_divergencia_texto` (0.5), `qualidade.foco_min`/`foco_critico` (40/12), `qualidade.brilho_min`/`brilho_critico` (60/35), `qualidade.reflexo_max`/`reflexo_critico` (0.12/0.3), `nomes.limiar_igual` (0.97), `nomes.limiar_provavelmente_igual` (0.85) e `fatura.idade_max_meses` (**sem padrão**: o fluxo comercial define). Os limiares de qualidade foram calibrados com imagens sintéticas e devem ser revistos com amostras reais anonimizadas.

