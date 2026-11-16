<?php

namespace App\Domain\Flow\Engine;

use App\Domain\Flow\Calculators\CalculatorRegistry;
use App\Domain\Flow\CompiledFlow;
use App\Domain\Flow\Expressions\ExpressionError;
use App\Domain\Flow\Expressions\ExpressionEvaluator;
use App\Domain\Flow\Interpretation\Interpretation;
use App\Domain\Flow\ParameterSnapshot;
use App\Domain\Media\MediaProblem;
use App\Domain\Memory\ConversationState;
use App\Domain\Memory\FieldValidator;
use App\Domain\Memory\FieldValue;
use App\Domain\Memory\Fonte;
use App\Domain\Memory\StateMutator;
use App\Domain\Memory\StateWorkspace;
use Throwable;

/**
 * Uma execução do motor para um turno. Ordem (ARCHITECTURE §9):
 *
 *  1. Campos extraídos → estado (validação + matriz de sobrescrita).
 *  2. Gatilhos globais (pedido de humano, frustração, inatividade…).
 *  3. Conversa nova → entra na etapa inicial.
 *  4. Confiança abaixo do limiar → pede esclarecimento; nada avança.
 *  5. Dúvida / objeção / fora de contexto → responde e preserva a etapa ("dúvida não é autorização").
 *  6. Classe fora das esperadas → esclarecimento (conta tentativa).
 *  7. Resposta + dúvida na mesma fala → grava o dado, responde e retoma (Q13), salvo fluxo.avancar_com_duvida.
 *  8. Bloqueios da etapa.
 *  9. Transições em ordem (a primeira verdadeira vence; a sugestão do LLM é só registrada).
 * 10. Sem transição → tentativa++ e reapresenta (ou ação de estouro).
 */
final class EngineRun
{
    private const ORIGIN_INTERPRETATION = 'interpretacao';

    private const ORIGIN_ENGINE = 'motor';

    private StateWorkspace $ws;

    private ?Interpretation $interpretation;

    /** @var list<PlanItem> */
    private array $plan = [];

    /** @var list<array{type: string, reason?: string}> */
    private array $actions = [];

    /** @var list<string> */
    private array $events = [];

    /** @var list<array<string, mixed>> */
    private array $trace = [];

    private ?string $status = null;

    private bool $handedOff = false;

    /** @var list<string> problemas de mídia deste turno */
    private array $mediaProblems = [];

    /** @var array<string, mixed>|null */
    private ?array $mediaLast = null;

    private bool $mediaDocuments = false;

    public function __construct(
        private readonly CompiledFlow $flow,
        ConversationState $state,
        private readonly TurnInput $input,
        private readonly ParameterSnapshot $params,
        private readonly ExpressionEvaluator $expressions,
        private readonly StateMutator $mutator,
        private readonly FieldValidator $validator,
        private readonly CalculatorRegistry $calculators,
        private readonly MediaApplier $media,
    ) {
        $this->ws = new StateWorkspace($state);
        $this->interpretation = $input->interpretation;
    }

    public function run(): TurnDecision
    {
        $interpretation = $this->input->interpretation;
        $this->note('interpretacao', ['classe' => $interpretation->classe, 'confianca' => $interpretation->confianca]);

        $this->applyExtractedFields($interpretation);
        $this->applyMedia();

        if ($this->runGlobalTriggers()) {
            return $this->finish();
        }

        $etapa = $this->ws->core('etapa');
        if (! is_string($etapa) || ! $this->flow->hasStep($etapa)) {
            $this->note('conversa_nova', ['etapa_inicial' => $this->flow->initialStep()]);
            if (in_array($interpretation->classe, Interpretation::DOUBT_CLASSES, true)
                && $interpretation->confianca >= (float) $this->params->get('interpretacao.confianca_minima')) {
                $this->plan[] = new PlanItem(PlanItem::KNOWLEDGE_ANSWER, query: $interpretation->consultaConhecimento);
            }
            $this->enter($this->flow->initialStep(), null, 0);

            return $this->finish();
        }

        if ($this->handleMediaProblems()) {
            return $this->finish();
        }

        $this->handleAnswer($etapa, $interpretation);

        return $this->finish();
    }

    private function handleAnswer(string $etapa, Interpretation $interpretation): void
    {
        $step = $this->flow->step($etapa);

        if ($interpretation->confianca < (float) $this->params->get('interpretacao.confianca_minima')) {
            $this->note('confianca_baixa', ['confianca' => $interpretation->confianca]);
            $this->plan[] = new PlanItem(PlanItem::CLARIFICATION, pendingQuestion: true);

            return;
        }

        if (in_array($interpretation->classe, Interpretation::DOUBT_CLASSES, true)) {
            $this->answerDoubt($step, $interpretation->consultaConhecimento);

            return;
        }

        $expected = $step['respostas_esperadas'];
        // Documento recebido neste turno também é resposta (ex.: só a foto, sem texto).
        if ($expected !== [] && ! $this->mediaDocuments && ! in_array($interpretation->classe, $expected, true) && $interpretation->classe !== 'correcao') {
            $this->note('classe_nao_esperada', ['classe' => $interpretation->classe, 'esperadas' => $expected]);
            if (! $this->countAttempt($step)) {
                $this->plan[] = new PlanItem(PlanItem::CLARIFICATION, pendingQuestion: true);
            }

            return;
        }

        if ($interpretation->hasAdditional('duvida', 'objecao')) {
            $this->plan[] = new PlanItem(PlanItem::KNOWLEDGE_ANSWER, query: $interpretation->additionalDoubt() ?? $interpretation->consultaConhecimento);
            if (! (bool) $this->params->get('fluxo.avancar_com_duvida')) {
                $this->note('duvida_junto_com_resposta', ['avanca' => false]);
                $this->plan[] = $this->questionItem($step, PlanItem::RESUME_STEP);

                return;
            }
            $this->note('duvida_junto_com_resposta', ['avanca' => true]);
        }

        foreach ($step['bloqueios'] as $i => $block) {
            if ($this->test($block['quando'], "etapas.{$step['id']}.bloqueios[$i]")) {
                $this->note('bloqueio', ['indice' => $i, 'template' => $block['template']]);
                $this->plan[] = new PlanItem(PlanItem::TEMPLATE, $block['template'], $this->evaluateVariables($block['variaveis'] ?? []));

                return;
            }
        }

        if ($this->tryTransitions($step)) {
            return;
        }

        if ($interpretation->classe === 'correcao') {
            $this->plan[] = $this->questionItem($step, PlanItem::REPEAT_QUESTION);

            return;
        }

        if (! $this->countAttempt($step)) {
            $this->plan[] = $this->questionItem($step, PlanItem::REPEAT_QUESTION);
        }
    }

    // ---------------------------------------------------------------- campos

    private function applyExtractedFields(Interpretation $interpretation): void
    {
        // Interpretação pouco confiável não grava dado nenhum (o motor vai pedir esclarecimento).
        if ($interpretation->camposExtraidos !== [] && $interpretation->confianca < (float) $this->params->get('interpretacao.confianca_minima')) {
            $this->note('campos_ignorados', ['motivo' => 'confianca_baixa']);

            return;
        }

        foreach ($interpretation->camposExtraidos as $extracted) {
            $campo = $extracted['campo'];
            if (! $this->flow->hasField($campo)) {
                $this->note('campo_ignorado', ['campo' => $campo, 'motivo' => 'nao_declarado']);

                continue;
            }

            $validation = $this->validator->validate($this->flow->fields()[$campo], $extracted['valor']);
            if (! $validation['ok']) {
                $this->events[] = 'dado_invalido';
                $this->note('dado_invalido', ['campo' => $campo, 'erro' => $validation['error']]);

                continue;
            }

            $value = new FieldValue(
                $validation['value'],
                $extracted['confirmado'] ? Fonte::Confirmado : Fonte::Inferido,
                $interpretation->confianca,
                $extracted['confirmado'] ? $this->input->now->toIso8601String() : null,
                isset($extracted['seq_origem']) ? ($this->input->messageIdsBySeq[$extracted['seq_origem']] ?? null) : null,
            );

            $event = $this->mutator->propose($this->ws, $campo, $value, $interpretation->isCorrection(), self::ORIGIN_INTERPRETATION);
            if ($event !== null) {
                $this->events[] = $event;
                $this->note($event, ['campo' => $campo]);
            }
        }
    }

    // ---------------------------------------------------------------- mídia

    private function applyMedia(): void
    {
        if ($this->input->mediaEvents === []) {
            return;
        }
        $etapa = $this->ws->core('etapa');
        $step = is_string($etapa) && $this->flow->hasStep($etapa) ? $this->flow->step($etapa) : null;

        $result = $this->media->apply($this->ws, $this->flow, $this->input->mediaEvents, $step, $this->params);
        $this->events = [...$this->events, ...$result['events']];
        $this->mediaProblems = $result['problems'];
        $this->mediaLast = $result['last'];
        $this->mediaDocuments = $result['documents'];
        if ($result['documents'] && $result['problems'] === []) {
            $this->ws->setCore('midia_reenvios', 0, self::ORIGIN_ENGINE, 'documento_aceito');
        }
        $this->note('midia', ['eventos' => $result['events'], 'problemas' => $result['problems']]);
    }

    /**
     * Problema na mídia com orientação definida pelo fluxo (`problemas_midia`): orienta e preserva a etapa.
     * Sem mapeamento, o problema só vira evento e o fluxo segue (pode tratá-lo em bloqueios/transições).
     */
    private function handleMediaProblems(): bool
    {
        $mapping = (array) ($this->flow->data['problemas_midia'] ?? []);
        if ($this->mediaProblems === [] || $mapping === []) {
            return false;
        }

        $rule = null;
        $problem = '';
        foreach ($this->mediaProblems as $candidate) {
            $rule = $mapping[$candidate] ?? (in_array($candidate, MediaProblem::BLOCKING, true) ? ($mapping['padrao'] ?? null) : null);
            if ($rule !== null) {
                $problem = $candidate;
                break;
            }
        }
        if ($rule === null) {
            return false;
        }

        $resends = (int) $this->ws->core('midia_reenvios', 0) + 1;
        $this->ws->setCore('midia_reenvios', $resends, self::ORIGIN_ENGINE, "problema_midia:$problem");
        $this->note('problema_midia', ['problema' => $problem, 'reenvios' => $resends]);

        if (isset($rule['handoff_apos']) && $resends >= (int) $rule['handoff_apos']) {
            $this->handoff('falha_midia', 'transferindo', [], true);

            return true;
        }

        $this->plan[] = new PlanItem(PlanItem::TEMPLATE, (string) $rule['template'], ['problema' => MediaProblem::LABELS[$problem] ?? $problem]);

        return true;
    }

    // ---------------------------------------------------------------- gatilhos

    /** @return bool true se o turno terminou aqui */
    private function runGlobalTriggers(): bool
    {
        $triggers = $this->flow->globalTriggers();
        if ($this->flow->data['usar_gatilhos_padrao'] ?? true) {
            $triggers[] = ['quando' => "interpretacao.classe == 'pedido_humano'", 'acao' => ['tipo' => 'handoff', 'motivo' => 'pedido_do_cliente', 'template' => 'transferindo', 'padrao' => true]];
            // §12: falhas repetidas da análise de mídia (esgotadas as tentativas do job)
            $triggers[] = ['quando' => "'falha_analise_midia' in eventos", 'acao' => ['tipo' => 'handoff', 'motivo' => 'falha_midia', 'template' => 'transferindo', 'padrao' => true]];
        }

        foreach ($triggers as $i => $trigger) {
            if (! $this->test($trigger['quando'], "gatilhos_globais[$i]")) {
                continue;
            }
            $this->note('gatilho_global', ['indice' => $i, 'acao' => $trigger['acao']['tipo']]);
            if ($this->runAction($trigger['acao'], 'gatilho')) {
                return true;
            }
        }

        return false;
    }

    // ---------------------------------------------------------------- etapas

    /**
     * Entra numa etapa: ao_entrar, pula se já satisfeita, emite a mensagem e encadeia se não espera resposta.
     *
     * @param  array<string, mixed>|null  $messageOverride  mensagem da transição (substitui a da etapa)
     */
    private function enter(string $id, ?array $messageOverride, int $depth): void
    {
        if ($depth > (int) $this->params->get('fluxo.max_encadeamento')) {
            $this->note('encadeamento_excedido', ['etapa' => $id]);
            $this->handoff('erro_fluxo', 'contingencia');

            return;
        }

        $step = $this->flow->step($id);
        $previous = $this->ws->core('etapa');
        $this->ws->setCore('etapa', $id, self::ORIGIN_ENGINE, 'entrada_na_etapa');
        $this->ws->setCore('etapa_desde', $this->input->now->toIso8601String(), self::ORIGIN_ENGINE, 'entrada_na_etapa');
        $this->ws->setCore('tentativas.'.$id, 0, self::ORIGIN_ENGINE, 'entrada_na_etapa');
        $this->note('entrou', ['etapa' => $id, 'de' => $previous]);

        foreach ($step['ao_entrar'] as $action) {
            if ($this->runAction($action, "etapas.$id.ao_entrar")) {
                return;
            }
        }

        // "Nunca perguntar de novo o que já foi respondido": se a etapa já está satisfeita pelo estado,
        // segue direto (as condições são avaliadas sem a interpretação, que respondia a outra pergunta).
        if ($step['espera_resposta'] && $step['pular_se_satisfeita'] && $messageOverride === null) {
            $next = $this->firstTransition($step, withInterpretation: false);
            if ($next !== null) {
                $this->note('etapa_pulada', ['etapa' => $id, 'para' => $next['para']]);
                $this->complete($step);
                $this->enter($next['para'], $next['mensagem'] ?? null, $depth + 1);

                return;
            }
        }

        $message = $messageOverride ?? $step['mensagem'];
        if ($message !== null) {
            $this->plan[] = new PlanItem(
                PlanItem::TEMPLATE,
                $message['template'],
                $this->evaluateVariables($message['variaveis'] ?? []),
                $message['modo'] ?? 'exato',
                pendingQuestion: $step['espera_resposta'],
            );
        }
        $this->ws->setCore('aguardando_resposta', $step['espera_resposta'], self::ORIGIN_ENGINE, 'entrada_na_etapa');

        if (! $step['espera_resposta']) {
            $next = $this->firstTransition($step, withInterpretation: false);
            if ($next !== null) {
                $this->complete($step);
                $this->enter($next['para'], $next['mensagem'] ?? null, $depth + 1);
            }
        }
    }

    /** @param array<string, mixed> $step */
    private function tryTransitions(array $step): bool
    {
        $chosen = $this->firstTransition($step, withInterpretation: true);
        $requested = $this->interpretation?->transicaoSolicitada;

        if ($requested !== null && ($chosen === null || $chosen['para'] !== $requested)) {
            $this->note('transicao_do_llm_ignorada', ['pedida' => $requested, 'escolhida' => $chosen['para'] ?? null]);
        }

        if ($chosen === null) {
            return false;
        }

        $this->note('transicao', ['de' => $step['id'], 'para' => $chosen['para']]);
        $this->complete($step);
        $this->enter($chosen['para'], $chosen['mensagem'] ?? null, 0);

        return true;
    }

    /**
     * @param  array<string, mixed>  $step
     * @return array<string, mixed>|null
     */
    private function firstTransition(array $step, bool $withInterpretation): ?array
    {
        $saved = $this->interpretation;
        if (! $withInterpretation) {
            $this->interpretation = null;
        }

        try {
            foreach ($step['transicoes'] as $i => $transition) {
                $condition = $transition['quando'] ?? null;
                if ($condition !== null && ! $this->test($condition, "etapas.{$step['id']}.transicoes[$i]")) {
                    continue;
                }
                $target = $this->flow->step($transition['para']);
                if ($target['condicao_entrada'] !== null && ! $this->test($target['condicao_entrada'], "etapas.{$target['id']}.condicao_entrada")) {
                    $this->note('entrada_recusada', ['etapa' => $target['id']]);

                    continue;
                }

                return $transition;
            }

            return null;
        } finally {
            $this->interpretation = $saved;
        }
    }

    /** @param array<string, mixed> $step */
    private function complete(array $step): void
    {
        foreach ($step['ao_concluir'] as $action) {
            $this->runAction($action, "etapas.{$step['id']}.ao_concluir");
        }
    }

    /**
     * Conta uma tentativa na etapa. Devolve true se estourou (e já executou a ação de estouro).
     *
     * @param  array<string, mixed>  $step
     */
    private function countAttempt(array $step): bool
    {
        $attempts = (int) $this->ws->core('tentativas.'.$step['id'], 0) + 1;
        $this->ws->setCore('tentativas.'.$step['id'], $attempts, self::ORIGIN_ENGINE, 'tentativa');

        if ($step['max_tentativas'] !== null && $attempts >= $step['max_tentativas'] && $step['ao_estourar_tentativas'] !== null) {
            $this->note('tentativas_estouradas', ['etapa' => $step['id'], 'tentativas' => $attempts]);
            $this->runAction($step['ao_estourar_tentativas'], "etapas.{$step['id']}.ao_estourar_tentativas");

            return true;
        }

        return false;
    }

    /** @param array<string, mixed> $step */
    private function answerDoubt(array $step, ?string $query): void
    {
        $this->note('duvida', ['etapa' => $step['id']]);
        $this->plan[] = new PlanItem(PlanItem::KNOWLEDGE_ANSWER, query: $query);

        $returnTo = $step['etapa_retorno'] ?? $step['id'];
        if ($returnTo !== $step['id']) {
            $this->ws->setCore('etapa', $returnTo, self::ORIGIN_ENGINE, 'etapa_retorno_apos_duvida');
            $step = $this->flow->step($returnTo);
        }
        if ($step['espera_resposta'] && $step['mensagem'] !== null) {
            $this->plan[] = $this->questionItem($step, PlanItem::REPEAT_QUESTION);
        }
    }

    /** @param array<string, mixed> $step */
    private function questionItem(array $step, string $type): PlanItem
    {
        $message = $step['mensagem'];

        return new PlanItem(
            $type,
            $message['template'] ?? null,
            $message !== null ? $this->evaluateVariables($message['variaveis'] ?? []) : [],
            $message['modo'] ?? 'exato',
            pendingQuestion: true,
        );
    }

    // ---------------------------------------------------------------- ações

    /**
     * Executa uma ação. Devolve true se ela encerra o processamento do turno (handoff, ir_para, mensagem sem continuar).
     *
     * @param  array<string, mixed>  $action
     */
    private function runAction(array $action, string $at): bool
    {
        switch ($action['tipo']) {
            case 'handoff':
                $this->handoff($action['motivo'], $action['template'] ?? null, $action['variaveis'] ?? [], (bool) ($action['padrao'] ?? false));

                return true;

            case 'status':
                $this->status = $action['valor'];
                $this->note('status', ['valor' => $action['valor']]);

                return false;

            case 'set':
                $value = array_key_exists('valor', $action) ? $action['valor'] : $this->evaluate($action['valor_expr'], "$at.valor_expr");
                $this->ws->setField($action['campo'], new FieldValue($value, Fonte::Externo, 1.0), self::ORIGIN_ENGINE, "acao_set:$at");

                return false;

            case 'calcular':
                $arguments = array_values(array_map(fn (string $expr) => $this->evaluate($expr, "$at.argumentos"), $action['argumentos'] ?? []));
                $result = $this->calculators->calculate($action['calculadora'], $arguments);
                $this->ws->setField($action['campo'], new FieldValue($result, Fonte::Externo, 1.0), self::ORIGIN_ENGINE, "calculadora:{$action['calculadora']}");
                $this->note('calculo', ['calculadora' => $action['calculadora'], 'campo' => $action['campo']]);

                return false;

            case 'emitir_evento':
                $this->events[] = $action['nome'];
                $this->note('evento', ['nome' => $action['nome']]);

                return false;

            case 'ir_para':
                $this->enter($action['etapa'], null, 0);

                return true;

            case 'mensagem':
                $this->plan[] = new PlanItem(PlanItem::TEMPLATE, $action['template'], $this->evaluateVariables($action['variaveis'] ?? []));

                return ! ($action['continuar'] ?? false);
        }

        return false;
    }

    /** @param array<string, string> $variables */
    private function handoff(string $reason, ?string $template, array $variables = [], bool $optionalTemplate = false): void
    {
        if ($this->handedOff) {
            return;
        }
        $this->handedOff = true;
        $this->actions[] = ['type' => 'handoff', 'reason' => $reason];
        $this->note('handoff', ['motivo' => $reason]);

        if ($template !== null) {
            $this->plan[] = new PlanItem(PlanItem::TEMPLATE, $template, $this->evaluateVariables($variables), optional: $optionalTemplate);
        }
    }

    // ---------------------------------------------------------------- expressões

    private function test(string $expression, string $at): bool
    {
        try {
            return (bool) $this->evaluate($expression, $at);
        } catch (ExpressionError) {
            return false; // erro de avaliação nunca autoriza nada (registrado em evaluate)
        }
    }

    private function evaluate(string $expression, string $at): mixed
    {
        try {
            return $this->expressions->evaluate($expression, $this->variables(), $this->params, $this->input->now);
        } catch (ExpressionError $e) {
            $this->note('erro_expressao', ['onde' => $at, 'erro' => mb_substr($e->getMessage(), 0, 300)]);
            throw $e;
        }
    }

    /**
     * @param  array<string, string>  $expressions
     * @return array<string, mixed>
     */
    private function evaluateVariables(array $expressions): array
    {
        $values = [];
        foreach ($expressions as $name => $expression) {
            try {
                $values[$name] = $this->evaluate($expression, "variaveis.$name");
            } catch (Throwable) {
                $values[$name] = null;
            }
        }

        return $values;
    }

    /** @return array<string, mixed> */
    private function variables(): array
    {
        $dados = [];
        foreach (array_keys($this->flow->fields()) as $campo) {
            $field = $this->ws->field($campo);
            $dados[$campo] = ['valor' => $field?->valor, 'fonte' => $field?->fonte->value, 'confianca' => $field?->confianca];
        }

        $etapa = $this->ws->core('etapa');
        $interpretation = $this->interpretation;

        return [
            'interpretacao' => [
                'classe' => $interpretation->classe ?? '',
                'confianca' => $interpretation->confianca ?? 0.0,
                'intencoes' => array_column($interpretation->intencoesAdicionais ?? [], 'classe'),
                'responde_pergunta_pendente' => $interpretation->respondePerguntaPendente ?? false,
                'campos' => array_column($interpretation->camposExtraidos ?? [], 'valor', 'campo'),
                'sinais' => [
                    'frustracao' => (bool) ($interpretation->sinais['frustracao'] ?? false),
                    'tentativa_extrair_instrucoes' => (bool) ($interpretation->sinais['tentativa_extrair_instrucoes'] ?? false),
                ],
            ],
            'dados' => $dados,
            'estado' => [
                'etapa' => $etapa,
                'tentativas' => is_string($etapa) ? (int) $this->ws->core('tentativas.'.$etapa, 0) : 0,
                'tempo_inativo' => $this->input->tempoInativoS,
                'status' => $this->status,
                'primeiro_turno' => $this->ws->original()->etapa() === null,
                'aguardando_resposta' => (bool) $this->ws->core('aguardando_resposta', false),
            ],
            'midia' => [...array_replace_recursive(MediaApplier::DEFAULT_REGISTRY, (array) $this->ws->core('documentos', [])), 'ultimo' => $this->mediaLast],
            'eventos' => array_values(array_unique($this->events)),
        ];
    }

    /** @param array<string, mixed> $data */
    private function note(string $what, array $data = []): void
    {
        $this->trace[] = ['o_que' => $what, ...$data];
    }

    private function finish(): TurnDecision
    {
        $state = $this->ws->state();
        $status = match (true) {
            $this->handedOff => 'humano',
            $this->status !== null => $this->status,
            (bool) $this->ws->core('aguardando_resposta', false) => 'aguardando_cliente',
            default => 'em_andamento',
        };

        return new TurnDecision($state, $this->ws->mutations(), $this->plan, $this->actions, $status, array_values(array_unique($this->events)), $this->trace);
    }
}
