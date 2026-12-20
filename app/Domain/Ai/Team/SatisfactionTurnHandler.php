<?php

namespace App\Domain\Ai\Team;

use App\Domain\Ai\Runtime\AgentTurnHandler;
use App\Domain\Conversation\Enums\ConversationStatus;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Conversation\Turn\OutboundMessage;
use App\Domain\Conversation\Turn\TurnContext;
use App\Domain\Conversation\Turn\TurnHandler;
use App\Domain\Conversation\Turn\TurnResult;
use App\Domain\Memory\StateRepository;

/**
 * Põe a pesquisa de satisfação em volta do turno dos agentes (D-146), sem gravar nada aqui:
 * - o cliente respondeu só a nota → agradece, sem chamar modelo nenhum;
 * - a nota veio com mais alguma coisa → guarda a nota e o agente responde normalmente;
 * - o atendimento chegou ao fim (venda ou encerramento) → a pergunta vai junto com a última resposta.
 */
final class SatisfactionTurnHandler implements TurnHandler
{
    public function __construct(
        private readonly AgentTurnHandler $agents,
        private readonly Satisfaction $satisfaction,
        private readonly StateRepository $states,
    ) {}

    public function handle(TurnContext $context): TurnResult
    {
        if (! TeamSettings::csat($context->tenant) || $context->turn->dry_run || $context->turn->shadow) {
            return $this->agents->handle($context);
        }

        $csat = [];
        $pending = $this->satisfaction->pending($context->conversation);
        $hasFiles = MessageAttachment::query()->whereIn('message_id', $context->messages->pluck('id'))->exists();
        $text = trim($context->messages->map(fn (Message $m) => (string) $m->content)->implode("\n"));
        $answer = $pending !== null && ! $hasFiles ? Satisfaction::parse($text) : null;
        if ($pending !== null && $answer !== null) {
            $csat['answer'] = ['survey' => $pending->id, 'score' => $answer['score']];
            if ($answer['only']) {
                $etapa = $this->states->load($context->conversation)->etapa();

                return new TurnResult(
                    messages: [new OutboundMessage(Satisfaction::thanks($answer['score']), 800)],
                    etapa: $etapa,
                    status: in_array($etapa, TeamMetrics::stages('lost'), true) ? ConversationStatus::Encerrada : ConversationStatus::AguardandoCliente,
                    audit: ['csat' => $csat, 'decision' => ['pesquisa' => $answer['score']]],
                );
            }
        }

        $result = $this->agents->handle($context);
        $final = [...TeamMetrics::stages('sale'), ...TeamMetrics::stages('lost')];
        $messages = $result->messages;
        if ($messages !== [] && in_array($result->etapa, $final, true) && ! $this->satisfaction->alreadyAsked($context->conversation)) {
            $messages[] = new OutboundMessage(Satisfaction::QUESTION, 1500);
            $csat = [...$csat, 'ask' => true, 'agent' => $result->audit['decision']['agente'] ?? null];
        }

        return $csat === [] ? $result : new TurnResult(...[...get_object_vars($result), 'messages' => $messages, 'audit' => [...$result->audit, 'csat' => $csat]]);
    }
}
