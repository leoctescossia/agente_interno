<?php

namespace App\Domain\Ai\Runtime;

use App\Domain\Ai\Workflows\FlowImages;
use App\Domain\Ai\Workflows\Graph;
use App\Domain\Bitrix\BitrixExports;
use App\Domain\Conversation\Models\Message;
use App\Domain\Knowledge\Tools\KnowledgeSearchTool;
use App\Domain\Knowledge\Tools\ToolRunner;
use App\Domain\Llm\Models\OutputRule;
use App\Domain\Media\Validation\DocumentValidator;
use App\Domain\Memory\FieldValidator;
use App\Domain\Memory\FieldValue;
use App\Domain\Memory\Fonte;
use App\Domain\Memory\StateMutator;
use App\Domain\Response\OutputValidator;
use App\Domain\Response\ValidationContext;
use App\Domain\Response\Violation;
use App\Domain\Webhooks\ConversationDistributor;

/**
 * Percorre o grafo de um fluxo para um turno (docs/AGENTES.md §4–§6).
 *
 * Começa no gatilho (ou no agente responsável, se o gatilho retoma), executa cada nó e segue pela
 * saída escolhida. Agentes passam a vez só para agentes ligados por `transferencia` e consultam só os
 * ligados por `consulta`. Falha num nó segue pela saída `erro` (uma vez); sem ela, a execução falha.
 * O resultado fica no RunState: rascunho da resposta e estado de trabalho; nada é gravado aqui.
 */
final class GraphRunner
{
    private const MAX_NODE_VISITS = 60;

    public function __construct(
        private readonly AgentRunner $agents,
        private readonly ConditionEvaluator $conditions,
        private readonly StateMutator $mutator,
        private readonly FieldValidator $fields,
        private readonly ToolRunner $tools,
        private readonly OutputValidator $validator,
        private readonly ConversationDistributor $distribution,
        private readonly BitrixExports $bitrix,
    ) {}

    /** @throws ExecutionError */
    public function run(RunState $run): void
    {
        $run->consult = function (LoadedAgent $from, string $key, string $question) use ($run): string {
            $target = $run->agentByKey($key);
            if ($target === null || ! in_array($target, $run->linkedAgents($from, 'consulta'), true)) {
                return "Você não tem ligação de consulta com `$key`.";
            }
            $run->timeline[] = ['de' => $from->key(), 'tipo' => 'pergunta a '.$target->name(), 'texto' => $question, 'para' => $target->key()];

            return $this->agents->consult($run, $from, $target, $question);
        };

        $nodeId = $this->start($run);
        $visits = 0;
        while ($nodeId !== null) {
            $node = $run->graph->node($nodeId);
            if ($node === null) {
                throw new ExecutionError(ExecutionError::CONFIG, "Nó `$nodeId` não existe.", null);
            }
            if (++$visits > self::MAX_NODE_VISITS) {
                throw new ExecutionError(ExecutionError::CYCLE, 'O fluxo entrou em ciclo.', $nodeId);
            }

            try {
                $run->checkGuards($nodeId);
                $nodeId = $this->execute($run, $node);
            } catch (ExecutionError $e) {
                // Parada pedida no painel nunca segue pela saída de erro: encerra o turno.
                $errorExit = $e->reason === ExecutionError::CANCELLED || ($e->isGuard() && $run->error !== null) ? null : $run->graph->next($e->nodeId ?? $nodeId, Graph::ERROR);
                if ($errorExit === null || $run->error !== null) {
                    throw $e;
                }
                $run->error = ['node' => $e->nodeId ?? $nodeId, 'reason' => $e->reason, 'message' => $e->getMessage()];
                // O rascunho até aqui pode ser justamente o problema (ex.: recusado pelo validador): recomeça.
                $run->drafts = [];
                $run->draftOwners = [];
                $run->draftedBy = null;
                $run->recorder->event('node.error_exit', ['node_id' => $e->nodeId ?? $nodeId, 'reason' => $e->reason, 'message' => $e->getMessage(), 'next' => $errorExit]);
                $nodeId = $errorExit;
            }
        }
    }

    private function start(RunState $run): string
    {
        $trigger = $run->graph->trigger() ?? throw new ExecutionError(ExecutionError::CONFIG, 'O fluxo não tem gatilho.', null);
        $responsible = $run->responsible();
        $run->assignedKey = $this->assignedAgent($run, $responsible);
        if (($trigger['data']['retomar_responsavel'] ?? false) && $responsible !== null && ($agent = $run->agentByKey($responsible)) !== null) {
            $run->entryDone = true;
            $run->recorder->event('execution.resumed', ['agent' => $responsible, 'node_id' => $agent->nodeId]);

            return $agent->nodeId;
        }

        return $run->graph->next($trigger['id']) ?? throw new ExecutionError(ExecutionError::CONFIG, 'O gatilho não está ligado a nenhum nó.', $trigger['id']);
    }

    /**
     * Atendente que a distribuição da equipe deu a esta conversa (chave do agente), se ela se aplica. Só se decide
     * um atendente novo quando a conversa ainda não tem responsável: quem já estava em atendimento não é trocado.
     */
    private function assignedAgent(RunState $run, ?string $responsible): ?string
    {
        $flowAgents = array_map(fn (LoadedAgent $a) => $a->agent->id, array_values($run->agents));
        $result = $this->distribution->agentFor($run->turn->conversation, $flowAgents, mayAssign: $responsible === null);
        if ($result === null) {
            return null;
        }
        $run->distributionPool = $result['pool'];

        return ($run->agents[$result['agent']] ?? null)?->key();
    }

    /**
     * Executa o nó e devolve o próximo (null = fim).
     *
     * @param  array{id: string, type: string, data: array<string, mixed>}  $node
     *
     * @throws ExecutionError
     */
    private function execute(RunState $run, array $node): ?string
    {
        $id = $node['id'];
        $data = $node['data'];

        return match ($node['type']) {
            'gatilho' => $run->graph->next($id),
            'agente' => $this->agent($run, $id),
            'condicao' => $this->simpleStep($run, $node, function () use ($run, $id, $data): array {
                $handle = $this->conditions->choose($data, $run);

                return [['saida' => $handle], $run->graph->next($id, $handle) ?? $run->graph->next($id, Graph::ELSE)];
            }),
            'midia' => $this->simpleStep($run, $node, fn () => [$this->applyMedia($run, $data), $run->graph->next($id)]),
            'conhecimento' => $this->simpleStep($run, $node, fn () => [$this->knowledge($run, $data), $run->graph->next($id)]),
            'transformar' => $this->simpleStep($run, $node, fn () => [$this->transform($run, $data), $run->graph->next($id)]),
            'validador' => $this->validate($run, $node),
            'bitrix' => $this->simpleStep($run, $node, fn () => [$this->exportToBitrix($run), $run->graph->next($id)]),
            'resposta' => $this->reply($run, $node),
            default => throw new ExecutionError(ExecutionError::CONFIG, "Tipo de nó desconhecido: {$node['type']}.", $id),
        };
    }

    /** @throws ExecutionError */
    private function agent(RunState $run, string $nodeId): ?string
    {
        $agent = $run->agentAt($nodeId) ?? throw new ExecutionError(ExecutionError::CONFIG, 'Agente do nó não está publicado.', $nodeId);

        // Lead retomado pelo follow-up: o agente dele assume o lugar do primeiro atendente do turno.
        if ($run->followUp !== null && ($run->followUpNode ??= $nodeId) === $nodeId) {
            $run->entryDone = true;
            $agent = $run->followUp->at($nodeId);
        }
        // Primeiro atendente do turno: a distribuição troca pelo que ficou com este cliente. A troca acontece aqui, e
        // não no início, para o cliente continuar passando pelos nós de mídia e conhecimento que vêm antes do agente.
        if (! $run->entryDone) {
            $run->entryDone = true;
            $assigned = $run->assignedKey !== null ? $run->agentByKey($run->assignedKey) : null;
            if ($assigned !== null && $assigned->nodeId !== $nodeId && in_array($agent->agent->id, $run->distributionPool, true)) {
                $run->recorder->event('distribution.assigned', ['from' => $agent->key(), 'to' => $assigned->key(), 'node_id' => $assigned->nodeId]);

                return $assigned->nodeId;
            }
        }
        $output = $this->agents->run($run, $agent, $run->error !== null ? 'contingencia' : 'no');
        $this->apply($run, $agent, $output);

        if ($output->acao === AgentOutput::TRANSFER && $output->transferirPara !== null) {
            $target = $run->agentByKey($output->transferirPara) ?? throw new ExecutionError(ExecutionError::CONFIG, "Agente `{$output->transferirPara}` não está no fluxo.", $nodeId);
            $pair = $agent->key().'>'.$target->key();
            if (in_array($pair, $run->transferPairs, true)) {
                throw new ExecutionError(ExecutionError::CYCLE, "{$agent->name()} passou a vez para {$target->name()} de novo no mesmo turno.", $nodeId);
            }
            $run->transferPairs[] = $pair;
            if (++$run->transfers > (int) $run->params->get('execucao.max_transferencias')) {
                throw new ExecutionError(ExecutionError::MAX_TRANSFERS, 'Limite de passagens de vez por turno atingido.', $nodeId);
            }
            $run->ws->setCore('resumo_passagem', ['de' => $agent->key(), 'para' => $target->key(), 'texto' => $output->resumo, 'em' => now()->toIso8601String()], $agent->key(), 'passou_a_vez');
            $run->ws->setCore('agente_responsavel', $target->key(), $agent->key(), 'passou_a_vez');
            $run->timeline[] = ['de' => $agent->key(), 'tipo' => 'passou a vez para '.$target->name(), 'texto' => $output->resumo, 'para' => $target->key()];
            $run->recorder->event('agent.transfer', ['from' => $agent->key(), 'to' => $target->key(), 'summary' => $output->resumo, 'etapa' => $output->etapa]);

            return $target->nodeId;
        }

        $run->ws->setCore('agente_responsavel', $agent->key(), $agent->key(), 'conduz_a_conversa');
        $run->finished = $output->acao === AgentOutput::FINISH;

        return $run->graph->next($nodeId);
    }

    /** Aplica a saída do agente ao contexto compartilhado e ao rascunho. */
    private function apply(RunState $run, LoadedAgent $agent, AgentOutput $output): void
    {
        $key = $agent->key();
        $previous = $run->etapa();
        $run->ws->setCore('etapa', $output->etapa, $key, 'classificacao_do_agente');
        $run->ws->setCore('motivo_etapa', $output->motivoEtapa, $key, 'classificacao_do_agente');
        if ($previous !== $output->etapa) {
            $run->recorder->event('stage.changed', ['from' => $previous, 'to' => $output->etapa, 'agent' => $key, 'reason' => $output->motivoEtapa]);
        }

        $lastMessage = $run->turn->messages->last();
        foreach ($output->dados as $item) {
            $definition = $run->graph->fieldDefinition($item['campo']);
            $raw = $definition['type'] === 'boolean' ? self::bool($item['valor']) : $item['valor'];
            $check = $this->fields->validate($definition, $raw);
            $value = new FieldValue(
                $check['ok'] ? $check['value'] : $item['valor'],
                $item['confirmado'] ? Fonte::Confirmado : Fonte::Inferido,
                $output->confianca,
                $item['confirmado'] ? now()->toIso8601String() : null,
                $lastMessage instanceof Message ? $lastMessage->id : null,
            );
            if ($check['ok']) {
                $this->mutator->propose($run->ws, $item['campo'], $value, $item['confirmado'], $key);
            } else {
                $run->ws->reject($item['campo'], $value, $key, (string) $check['error']);
            }
        }

        $run->addNote($key, $output->notas);
        $run->lastAction = $output->acao;
        if ($output->mensagens !== []) {
            $this->setDrafts($run, $key, $output->mensagens);
        }
        if ($output->acao !== AgentOutput::TRANSFER) {
            $run->timeline[] = ['de' => $key, 'tipo' => $output->acao, 'texto' => implode("\n", $output->mensagens)];
        }
        $run->recorder->event('agent.output', ['agent' => $key, 'acao' => $output->acao, 'etapa' => $output->etapa,
            'mensagens' => $output->mensagens, 'notas' => $output->notas, 'transferir_para' => $output->transferirPara]);
    }

    /**
     * Rascunho: cada agente substitui as próprias mensagens e mantém as dos outros (ex.: "vou te
     * passar para o especialista" + a resposta do especialista).
     *
     * @param  list<string>  $messages
     */
    private function setDrafts(RunState $run, string $agentKey, array $messages): void
    {
        $kept = [];
        foreach ($run->drafts as $i => $text) {
            if (($run->draftOwners[$i] ?? null) !== $agentKey) {
                $kept[] = [$text, $run->draftOwners[$i] ?? null];
            }
        }
        foreach ($messages as $text) {
            $kept[] = [$text, $agentKey];
        }
        $run->drafts = array_column($kept, 0);
        $run->draftOwners = array_column($kept, 1);
        $run->draftedBy = $agentKey;
    }

    /**
     * Nós sem modelo: grava um passo com o resultado.
     *
     * @param  array{id: string, type: string, data: array<string, mixed>}  $node
     * @param  callable(): array{0: array<string, mixed>, 1: string|null}  $work
     */
    private function simpleStep(RunState $run, array $node, callable $work): ?string
    {
        $started = hrtime(true);
        $step = $run->recorder->startStep(['node_id' => $node['id'], 'node_type' => $node['type']]);
        try {
            [$output, $next] = $work();
        } catch (ExecutionError $e) {
            $run->recorder->finishStep($step, ['status' => 'erro', 'error' => $e->getMessage(), 'latency_ms' => (int) ((hrtime(true) - $started) / 1_000_000)]);

            throw $e;
        }
        $run->recorder->finishStep($step, ['status' => 'ok', 'output' => $output, 'latency_ms' => (int) ((hrtime(true) - $started) / 1_000_000)]);

        return $next;
    }

    /**
     * Nó Mídia: aplica aos dados do cliente os campos lidos dos documentos (fonte `documento`, pela
     * matriz de sobrescrita). `mapa` liga o campo extraído ao campo do fluxo; sem mapa, vale o mesmo nome.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function applyMedia(RunState $run, array $data): array
    {
        $map = is_array($data['mapa'] ?? null) ? $data['mapa'] : [];
        $minConfidence = (float) $run->params->get('midia.campo_confianca_min');
        $cleared = $this->replaceInvoice($run, $map);
        $applied = [];
        foreach ($run->mediaDetails as $media) {
            if (($media['status'] ?? null) !== 'analyzed') {
                continue;
            }
            // Outra parte de um documento já lido (ex.: o verso): os campos já vieram; só o lado soma.
            if (($media['sinais']['parte_de'] ?? null) !== null) {
                $target = is_string($map['lado'] ?? null) ? $map['lado'] : 'lado';
                if (is_string($media['lado'] ?? null) && $run->graph->field($target) !== null) {
                    $this->mutator->propose($run->ws, $target, new FieldValue($this->documentSide($run, $target, $media['lado']), Fonte::Documento, 1.0), false, 'midia');
                    $applied[] = $target;
                }

                continue;
            }
            foreach ((array) ($media['campos'] ?? []) as $name => $field) {
                $target = is_string($map[$name] ?? null) ? $map[$name] : $name;
                if ($run->graph->field($target) === null || ! is_array($field) || ($field['valor'] ?? null) === null
                    || (float) ($field['confianca'] ?? 0) < $minConfidence) {
                    continue;
                }
                $definition = $run->graph->fieldDefinition($target);
                $value = $field['valor'];
                // Extração transcreve números no formato brasileiro ("556,40"); o validador do campo espera número.
                if (is_string($value) && in_array($definition['type'], ['number', 'integer'], true)) {
                    $value = DocumentValidator::number($value) ?? $value;
                }
                if ($name === 'lado') {
                    $value = $this->documentSide($run, $target, $value);
                }
                $check = $this->fields->validate($definition, $value);
                if (! $check['ok']) {
                    continue;
                }
                $this->mutator->propose($run->ws, $target, new FieldValue($check['value'], Fonte::Documento, (float) $field['confianca']), false, 'midia');
                $applied[] = $target;
            }
        }

        // O que ficou sem leitura na fatura aceita continua pendente nos próximos turnos (D-159).
        foreach ($run->mediaDetails as $media) {
            $invoice = $media['validacoes']['fatura'] ?? null;
            if (($media['sinais']['parte_de'] ?? null) !== null || ! is_array($invoice) || ($invoice['valida'] ?? false) !== true) {
                continue;
            }
            $ask = array_map(fn ($f) => is_string($map[$f] ?? null) ? $map[$f] : (string) $f, (array) ($invoice['a_confirmar'] ?? []));
            $ask = array_values(array_filter($ask, fn (string $f) => $run->graph->field($f) !== null));
            if ($ask !== [] || $run->ws->core('fatura_a_confirmar') !== null) {
                $run->ws->setCore('fatura_a_confirmar', $ask, 'midia', 'leitura_da_fatura');
            }
        }

        return ['arquivos' => count($run->media), 'campos_aplicados' => array_values(array_unique($applied)), 'campos_limpos' => $cleared];
    }

    /**
     * Lado do documento: frente e verso chegando em arquivos separados (no mesmo turno ou em turnos
     * diferentes) somam "ambos". Um lado só, depois de um documento completo, é documento novo.
     */
    private function documentSide(RunState $run, string $target, mixed $value): mixed
    {
        $sides = [is_string($value) ? $value : ''];
        foreach ($run->mediaDetails as $media) {
            if (($media['status'] ?? null) === 'analyzed' && is_string($media['lado'] ?? null)) {
                $sides[] = $media['lado'];
            }
        }
        $current = $run->ws->field($target)?->valor;
        if ($current === 'frente' || $current === 'verso') {
            $sides[] = $current;
        }

        return in_array('ambos', $sides, true) || (in_array('frente', $sides, true) && in_array('verso', $sides, true)) ? 'ambos' : $value;
    }

    /**
     * Fatura válida nova substitui a anterior: os campos da fatura que a nova não traz e que vieram de
     * documento são apagados. Sem isso, a conta de outra pessoa da família (oferecida quando a primeira
     * é inelegível) herdaria `baixa_renda`/`energia_injetada_kwh` da anterior e seria recusada de novo.
     *
     * @param  array<string, mixed>  $map
     * @return list<string>
     */
    private function replaceInvoice(RunState $run, array $map): array
    {
        $minConfidence = (float) $run->params->get('midia.campo_confianca_min');
        $names = [];
        $read = [];
        foreach ($run->mediaDetails as $media) {
            if (($media['status'] ?? null) !== 'analyzed' || ($media['tipo'] ?? null) !== 'fatura_energia'
                || ($media['sinais']['parte_de'] ?? null) !== null || ($media['validacoes']['fatura']['valida'] ?? false) !== true) {
                continue;
            }
            foreach ((array) ($media['campos'] ?? []) as $name => $field) {
                $target = is_string($map[$name] ?? null) ? $map[$name] : (string) $name;
                $names[$target] = true;
                // Lido com pouca certeza não é aplicado: o valor da conta anterior também não pode ficar.
                if (is_array($field) && ($field['valor'] ?? null) !== null && (float) ($field['confianca'] ?? 0) >= $minConfidence) {
                    $read[$target] = true;
                }
            }
        }

        $cleared = [];
        foreach (array_keys(array_diff_key($names, $read)) as $target) {
            if ($run->ws->field($target)?->fonte === Fonte::Documento) {
                $run->ws->removeField($target, 'midia', 'nova_fatura');
                $cleared[] = $target;
            }
        }

        return $cleared;
    }

    /**
     * Nó Base de conhecimento: busca pelo texto do cliente e põe os trechos no contexto dos agentes.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function knowledge(RunState $run, array $data): array
    {
        $query = trim($run->clientText);
        if (mb_strlen($query) < 2) {
            return ['trechos' => 0];
        }
        $categories = is_array($data['categorias'] ?? null) && $data['categorias'] !== [] ? $data['categorias'] : $run->params->get('conhecimento.categorias');
        $result = $this->tools->run(KnowledgeSearchTool::NAME, [
            'consulta' => mb_substr($query, 0, 1000),
            'categorias' => is_array($categories) ? array_values($categories) : null,
        ], $run->tools);

        $found = 0;
        foreach ($result->ok ? (array) ($result->output['trechos'] ?? []) : [] as $chunk) {
            if (is_array($chunk) && ! in_array((string) $chunk['id'], array_column($run->knowledge, 'id'), true)) {
                $run->knowledge[] = ['id' => (string) $chunk['id'], 'texto' => (string) $chunk['texto']];
                $found++;
            }
        }

        return ['trechos' => $found, 'erro' => $result->ok ? null : $result->error];
    }

    /**
     * Nó Transformar: atribui etapa, nota, mensagem (acrescenta ao rascunho) ou `dados.<campo>`.
     * Valores aceitam `{{etapa}}` e `{{dados.campo}}`.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function transform(RunState $run, array $data): array
    {
        // `substituir_mensagens`: as mensagens deste nó tomam o lugar das que o agente escreveu (ex.:
        // mensagem final fixa do roteiro). Sem mensagem no nó, a do agente fica.
        $replace = (bool) ($data['substituir_mensagens'] ?? false);
        $done = [];
        foreach ((array) ($data['atribuicoes'] ?? []) as $set) {
            if (! is_array($set)) {
                continue;
            }
            $field = (string) ($set['campo'] ?? '');
            $value = $this->interpolate((string) ($set['valor'] ?? ''), $run);
            if ($field === 'etapa' && in_array($value, $run->graph->stageKeys(), true)) {
                $run->ws->setCore('etapa', $value, 'transformar', 'definido_no_fluxo');
            } elseif ($field === 'nota') {
                $run->addNote('fluxo', $value);
            } elseif ($field === 'imagem' && FlowImages::validKey($value)) {
                if ($replace) {
                    [$run->drafts, $run->draftOwners, $replace] = [[], [], false];
                }
                $run->drafts[] = FlowImages::token($value);
                $run->draftOwners[] = 'fluxo';
            } elseif ($field === 'mensagem' && $value !== '') {
                if ($replace) {
                    [$run->drafts, $run->draftOwners, $replace] = [[], [], false];
                }
                $run->drafts[] = $value;
                $run->draftOwners[] = 'fluxo';
            } elseif (str_starts_with($field, 'dados.') && $run->graph->field(substr($field, 6)) !== null) {
                $check = $this->fields->validate($run->graph->fieldDefinition(substr($field, 6)), $value);
                if ($check['ok']) {
                    $run->ws->setField(substr($field, 6), new FieldValue($check['value'], Fonte::Externo), 'transformar', 'definido_no_fluxo');
                }
            } else {
                continue;
            }
            $done[] = $field;
        }

        return ['atribuidos' => $done];
    }

    /**
     * Nó Bitrix24: só marca o envio. Ele é registrado no commit do turno e roda na fila, para o cliente não
     * esperar e para um turno descartado não criar deal.
     *
     * @return array{agendado: bool, motivo: string|null}
     */
    private function exportToBitrix(RunState $run): array
    {
        $reason = $this->bitrix->skipReason($run->turn->conversation, $run->turn->turn);
        $run->exportToBitrix = $reason === null;

        return ['agendado' => $reason === null, 'motivo' => $reason];
    }

    /**
     * Nó Validador: confere o rascunho; com problemas, pede ao agente que redigiu para reescrever
     * (até `tentativas` vezes). Persistindo, segue pela saída `erro` (ou falha a execução).
     *
     * @param  array{id: string, type: string, data: array<string, mixed>}  $node
     *
     * @throws ExecutionError
     */
    private function validate(RunState $run, array $node): ?string
    {
        $attempts = max(0, (int) ($node['data']['tentativas'] ?? 1));
        $context = new ValidationContext(
            $run->params,
            (bool) ($node['data']['permite_pedir_documentos'] ?? true),
            $this->knownValues($run),
            $run->prompts,
            OutputRule::activeRules(),
            (bool) $run->turn->tenant->setting('identidade.pode_negar_ia'),
        );

        while (true) {
            $violations = $this->validator->validate($run->drafts, $context);
            $step = $run->recorder->startStep(['node_id' => $node['id'], 'node_type' => 'validador', 'input' => ['mensagens' => $run->drafts]]);
            $run->recorder->finishStep($step, [
                'status' => $violations === [] ? 'ok' : 'erro',
                'output' => ['violacoes' => array_map(fn (Violation $v) => $v->toArray(), $violations)],
            ]);
            if ($violations === []) {
                return $run->graph->next($node['id']);
            }

            $author = $run->draftedBy !== null ? $run->agentByKey($run->draftedBy) : null;
            if ($attempts-- <= 0 || $author === null) {
                throw new ExecutionError(ExecutionError::VALIDATION, 'A resposta não passou no validador: '
                    .implode('; ', array_map(fn (Violation $v) => "mensagem {$v->itemId}: {$v->detail}", $violations)), $node['id']);
            }

            $feedback = "O validador recusou suas mensagens. Reescreva corrigindo:\n"
                .implode("\n", array_map(fn (Violation $v) => "- mensagem {$v->itemId}: {$v->detail} ({$v->rule})", $violations));
            $run->recorder->event('validation.rewrite', ['agent' => $author->key(), 'violations' => array_map(fn (Violation $v) => $v->toArray(), $violations)]);
            $run->checkGuards($node['id']);
            $output = $this->agents->run($run, $author, 'reescrita', $feedback);
            $this->apply($run, $author, $output);
        }
    }

    /** @param array{id: string, type: string, data: array<string, mixed>} $node */
    private function reply(RunState $run, array $node): null
    {
        $fallback = trim((string) ($node['data']['texto_padrao'] ?? ''));
        if ($fallback !== '' && $run->drafts === []) {
            $run->drafts = [$this->interpolate($fallback, $run)];
            $run->draftOwners = ['fluxo'];
        }
        $step = $run->recorder->startStep(['node_id' => $node['id'], 'node_type' => 'resposta']);
        $run->recorder->finishStep($step, ['status' => 'ok', 'output' => ['mensagens' => $run->drafts]]);

        return null;
    }

    /** @return list<string> valores que pertencem a esta conversa (para o validador de dados de terceiros) */
    private function knownValues(RunState $run): array
    {
        $known = [$run->turn->conversation->conversation_key];
        foreach ($run->ws->state()->dados as $envelope) {
            $known[] = is_scalar($envelope['valor'] ?? null) ? (string) $envelope['valor'] : '';
        }
        foreach (Message::query()->where('conversation_id', $run->turn->conversation->id)->where('direction', Message::DIRECTION_IN)->pluck('content') as $content) {
            $known[] = (string) $content;
        }

        return $known;
    }

    private function interpolate(string $template, RunState $run): string
    {
        return trim((string) preg_replace_callback('/\{\{\s*([a-z0-9_.]+)\s*\}\}/', function (array $m) use ($run): string {
            $value = match (true) {
                $m[1] === 'etapa' => $run->etapa(),
                str_starts_with($m[1], 'dados.') => $run->ws->field(substr($m[1], 6))?->valor,
                default => null,
            };

            return is_scalar($value) ? (string) $value : '';
        }, $template));
    }

    private static function bool(string $value): ?bool
    {
        return match (mb_strtolower(trim($value))) {
            'true', 'sim', 's', '1', 'yes' => true,
            'false', 'nao', 'não', 'n', '0', 'no' => false,
            default => null,
        };
    }
}
