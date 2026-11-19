<?php

namespace App\Domain\Flow;

use App\Domain\Conversation\Enums\ConversationStatus;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Turn\TurnContext;
use App\Domain\Conversation\Turn\TurnFailed;
use App\Domain\Conversation\Turn\TurnHandler;
use App\Domain\Conversation\Turn\TurnResult;
use App\Domain\Flow\Engine\FlowEngine;
use App\Domain\Flow\Engine\PlanItem;
use App\Domain\Flow\Engine\TurnInput;
use App\Domain\Flow\Exceptions\FlowRuntimeError;
use App\Domain\Flow\Interpretation\Interpreter;
use App\Domain\Flow\Interpretation\InterpretRequest;
use App\Domain\Flow\Templates\MessagePacker;
use App\Domain\Flow\Templates\PlanRenderer;
use App\Domain\Flow\Templates\ResolvedItem;
use App\Domain\Flow\Templates\TemplateRepository;
use App\Domain\Knowledge\Tools\KnowledgeSearchTool;
use App\Domain\Knowledge\Tools\ToolContext;
use App\Domain\Knowledge\Tools\ToolRunner;
use App\Domain\Llm\LlmCallContext;
use App\Domain\Llm\Models\OutputRule;
use App\Domain\Llm\Prompts\PromptRepository;
use App\Domain\Media\Models\MediaAnalysis;
use App\Domain\Memory\ConversationState;
use App\Domain\Memory\HistoryLoader;
use App\Domain\Memory\StateChange;
use App\Domain\Memory\StateRepository;
use App\Domain\Memory\StateWorkspace;
use App\Domain\Response\Responder;
use App\Domain\Response\ValidationContext;

/**
 * Turno com motor de fluxo: estado → interpretação → decisão → texto. Não grava nada:
 * o novo estado e a auditoria voltam no TurnResult e são confirmados pelo orquestrador.
 */
final class FlowTurnHandler implements TurnHandler
{
    public function __construct(
        private readonly FlowRepository $flows,
        private readonly StateRepository $states,
        private readonly ParameterResolver $parameters,
        private readonly Interpreter $interpreter,
        private readonly FlowEngine $engine,
        private readonly TemplateRepository $templates,
        private readonly PlanRenderer $renderer,
        private readonly MessagePacker $packer,
        private readonly Responder $responder,
        private readonly PromptRepository $prompts,
        private readonly HistoryLoader $history,
        private readonly ToolRunner $tools,
    ) {}

    public function handle(TurnContext $context): TurnResult
    {
        try {
            $version = $this->flows->versionFor($context->conversation, $context->tenant);
        } catch (FlowRuntimeError $e) {
            throw new TurnFailed($e->getMessage(), 'sem_fluxo_publicado');
        }

        $flow = $version->flow();
        $state = $this->states->load($context->conversation);
        $params = $this->parameters->snapshot($version);

        $analyses = MediaAnalysis::query()
            ->where('conversation_id', $context->conversation->id)
            // Dry-run: as análises que o turno original consumiu; turno normal: as ainda não aplicadas.
            ->when($context->turn->dry_run,
                fn ($q) => $q->where('applied_turn_id', $context->turn->dry_run_of),
                fn ($q) => $q->whereNull('applied_at'))
            ->whereIn('status', [MediaAnalysis::ANALYZED, MediaAnalysis::REJECTED])
            ->orderBy('created_at')->orderBy('page')
            ->get();
        $mediaEvents = array_values($analyses->map(fn (MediaAnalysis $a) => self::mediaEvent($a))->all());

        $interpretation = $this->interpreter->interpret(new InterpretRequest($context, $flow, $state, $params, self::mediaSummary($mediaEvents)));

        $decision = $this->engine->decide($flow, $state, new TurnInput(
            $interpretation,
            now(),
            $context->messages->mapWithKeys(fn (Message $m) => [(int) $m->seq => $m->id])->all(),
            $mediaEvents,
            $this->idleSeconds($context),
        ), $params);

        $templates = $this->templates->forFlow($version->flow_definition_id);
        $items = $this->renderer->resolve($decision->plan, $templates, $state->core['ultima_pergunta'] ?? null);
        $withoutBase = $this->groundKnowledge($items, $context, $params);

        $etapaFinal = $decision->etapa();
        $composed = $this->responder->compose(
            $items,
            $this->validationContext($context, $decision->state, $etapaFinal !== null && $flow->hasStep($etapaFinal) ? $flow->step($etapaFinal) : null, $params),
            $templates,
            $this->responderContext($context, $decision->state, $flow, $etapaFinal),
            new LlmCallContext($context->conversation->id, $context->turn->id),
        );

        $actions = $decision->actions;
        if ($withoutBase && $params->get('conhecimento.sem_base_acao') === 'handoff' && ! in_array('handoff', array_column($actions, 'type'), true)) {
            $actions[] = ['type' => 'handoff', 'reason' => 'sem_base_conhecimento'];
        }
        if ($composed->handoffReason !== null && ! in_array('handoff', array_column($actions, 'type'), true)) {
            $actions[] = ['type' => 'handoff', 'reason' => $composed->handoffReason];
        }

        $ws = new StateWorkspace($decision->state);
        $pending = PlanRenderer::pendingQuestion($composed->items);
        if ($pending !== null) {
            $ws->setCore('ultima_pergunta', $pending, 'motor', 'pergunta_feita');
        }

        return new TurnResult(
            messages: $this->packer->pack(array_map(fn (ResolvedItem $i) => $i->text, $composed->items), $params),
            actions: $actions,
            etapa: $decision->etapa(),
            status: $decision->status !== null && $decision->status !== 'humano' ? ConversationStatus::from($decision->status) : null,
            flowVersion: $version->label(),
            stateChange: new StateChange($ws->state(), [...$decision->mutations, ...$ws->mutations()], $state->version, $version->id),
            mediaAnalysisIds: array_values(array_map(fn (MediaAnalysis $a) => $a->id, $analyses->all())),
            audit: [
                'interpretation' => $interpretation->toArray(),
                'decision' => [
                    ...$decision->toArray(),
                    'templates' => array_map(fn (ResolvedItem $i) => $i->templateKey.'@v'.$i->templateVersion.($i->origin !== 'template' ? ' ('.$i->origin.')' : ''), $composed->items),
                    'validacao' => $composed->validation,
                ],
                'parameters' => $params->values,
            ],
        );
    }

    /**
     * Para cada resposta de dúvida, busca trechos na base (ferramenta `busca_conhecimento`).
     * Sem trechos acima do limiar, o item continua sendo o template `sem_base`: o LLM nem é chamado.
     *
     * @param  list<ResolvedItem>  $items
     * @return bool true se alguma dúvida ficou sem base
     */
    private function groundKnowledge(array $items, TurnContext $context, ParameterSnapshot $params): bool
    {
        $toolContext = new ToolContext($params, $context->conversation->id, $context->turn->id);
        $clientText = trim($context->messages->map(fn (Message $m) => (string) $m->content)->implode(' '));
        $categories = $params->get('conhecimento.categorias');
        $withoutBase = false;

        foreach ($items as $item) {
            if ($item->planType !== PlanItem::KNOWLEDGE_ANSWER) {
                continue;
            }
            $query = trim((string) ($item->knowledgeQuery ?? '')) !== '' ? (string) $item->knowledgeQuery : $clientText;
            $item->knowledgeQuery = $query;
            $result = mb_strlen($query) >= 2
                ? $this->tools->run(KnowledgeSearchTool::NAME, ['consulta' => mb_substr($query, 0, 1000), 'categorias' => is_array($categories) ? array_values($categories) : null], $toolContext)
                : null;

            $chunks = $result?->ok ? (array) ($result->output['trechos'] ?? []) : [];
            $item->knowledge = array_values(array_map(fn ($c) => ['id' => (string) $c['id'], 'texto' => (string) $c['texto']], $chunks));
            $withoutBase = $withoutBase || $item->knowledge === [];
        }

        return $withoutBase;
    }

    /** @return array<string, mixed> evento completo para o motor (com valores; fica só no backend) */
    private static function mediaEvent(MediaAnalysis $analysis): array
    {
        return [
            'analysis_id' => $analysis->id,
            'attachment_id' => $analysis->attachment_id,
            'pagina' => $analysis->page,
            'status' => $analysis->status,
            'tipo' => $analysis->classification,
            'subtipo' => $analysis->document_subtype,
            'lado' => $analysis->side,
            'confianca' => $analysis->classification_confidence,
            'campos' => $analysis->fields ?? [],
            'validacoes' => $analysis->validations,
            'problemas' => $analysis->problems,
            'sinais' => $analysis->signals,
            'fatura' => $analysis->validations['fatura'] ?? null,
        ];
    }

    /**
     * Resumo para o interpretador: tipo, lado, problemas e QUAIS campos foram lidos — nunca os valores.
     *
     * @param  list<array<string, mixed>>  $events
     * @return list<array<string, mixed>>
     */
    private static function mediaSummary(array $events): array
    {
        return array_map(fn (array $e) => [
            'tipo' => $e['tipo'],
            'lado' => $e['lado'],
            'problemas' => $e['problemas'],
            'campos_lidos' => array_keys(array_filter((array) $e['campos'], fn ($f) => ($f['valor'] ?? null) !== null)),
        ], $events);
    }

    /** @param array<string, mixed>|null $step */
    private function validationContext(TurnContext $context, ConversationState $state, ?array $step, ParameterSnapshot $params): ValidationContext
    {
        $known = [$context->conversation->conversation_key];
        foreach ($state->dados as $envelope) {
            $known[] = is_scalar($envelope['valor'] ?? null) ? (string) $envelope['valor'] : '';
        }
        foreach (Message::query()->where('conversation_id', $context->conversation->id)->where('direction', Message::DIRECTION_IN)->get() as $message) {
            $known[] = (string) $message->content;
        }

        return new ValidationContext(
            $params,
            $step['permite_solicitar_midia'] ?? [],
            $known,
            [$this->prompts->get('interpreter')->content, $this->prompts->get('responder')->content],
            OutputRule::activeRules(),
            (bool) $context->tenant->setting('identidade.pode_negar_ia'),
        );
    }

    /** @return array<string, mixed> */
    private function responderContext(TurnContext $context, ConversationState $state, CompiledFlow $flow, ?string $etapa): array
    {
        $nome = $state->dados['nome_cliente']['valor'] ?? null;

        return [
            'estilo' => $context->tenant->setting('estilo'),
            'etapa' => $etapa !== null && $flow->hasStep($etapa) ? $flow->step($etapa)['titulo'] : null,
            'primeiro_nome_cliente' => is_string($nome) ? explode(' ', trim($nome))[0] : null,
            'falas_recentes' => array_slice($this->history->forTurn($context->turn, 3), -6),
            'mensagens_do_cliente_agora' => $context->messages->map(fn (Message $m) => (string) $m->content)->values()->all(),
        ];
    }

    /** Segundos entre a última mensagem do cliente ANTES deste turno e a primeira deste turno. */
    private function idleSeconds(TurnContext $context): ?int
    {
        $previous = Message::query()
            ->where('conversation_id', $context->conversation->id)
            ->where('direction', Message::DIRECTION_IN)
            ->where('seq', '<', $context->turn->input_from_seq)
            ->orderByDesc('seq')
            ->first();

        return $previous !== null ? (int) $previous->received_at->diffInSeconds($context->turn->first_message_at) : null;
    }
}
