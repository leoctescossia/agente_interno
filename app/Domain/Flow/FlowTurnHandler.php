<?php

namespace App\Domain\Flow;

use App\Domain\Conversation\Enums\ConversationStatus;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Turn\TurnContext;
use App\Domain\Conversation\Turn\TurnFailed;
use App\Domain\Conversation\Turn\TurnHandler;
use App\Domain\Conversation\Turn\TurnResult;
use App\Domain\Flow\Engine\FlowEngine;
use App\Domain\Flow\Engine\TurnInput;
use App\Domain\Flow\Exceptions\FlowRuntimeError;
use App\Domain\Flow\Interpretation\Interpreter;
use App\Domain\Flow\Interpretation\InterpretRequest;
use App\Domain\Flow\Templates\MessagePacker;
use App\Domain\Flow\Templates\PlanRenderer;
use App\Domain\Flow\Templates\TemplateRepository;
use App\Domain\Memory\StateChange;
use App\Domain\Memory\StateRepository;
use App\Domain\Memory\StateWorkspace;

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

        $interpretation = $this->interpreter->interpret(new InterpretRequest($context, $flow, $state, $params));

        $decision = $this->engine->decide($flow, $state, new TurnInput(
            $interpretation,
            now(),
            $context->messages->mapWithKeys(fn (Message $m) => [(int) $m->seq => $m->id])->all(),
            [],
            $this->idleSeconds($context),
        ), $params);

        $templates = $this->templates->forFlow($version->flow_definition_id);
        $rendered = $this->renderer->render($decision->plan, $templates, $state->core['ultima_pergunta'] ?? null);

        $ws = new StateWorkspace($decision->state);
        if ($rendered['pending_question'] !== null) {
            $ws->setCore('ultima_pergunta', $rendered['pending_question'], 'motor', 'pergunta_feita');
        }

        return new TurnResult(
            messages: $this->packer->pack($rendered['texts'], $params),
            actions: $decision->actions,
            etapa: $decision->etapa(),
            status: $decision->status !== null && $decision->status !== 'humano' ? ConversationStatus::from($decision->status) : null,
            flowVersion: $version->label(),
            stateChange: new StateChange($ws->state(), [...$decision->mutations, ...$ws->mutations()], $state->version, $version->id),
            audit: [
                'interpretation' => $interpretation->toArray(),
                'decision' => [...$decision->toArray(), 'templates' => $rendered['templates_used']],
                'parameters' => $params->values,
            ],
        );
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
