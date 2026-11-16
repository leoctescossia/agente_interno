<?php

namespace App\Domain\Conversation\Turn;

/**
 * Handler da Fase 1: o núcleo já recebe, agrupa, ordena e confirma turnos, mas ainda não
 * interpreta nem responde. Substituído pelo pipeline real (motor de fluxo + LLM) nas Fases 3 e 4.
 * Não é um mock: é o comportamento real e explícito "sem resposta" (mensagens ficam no_reply).
 */
final class NoReplyTurnHandler implements TurnHandler
{
    public function handle(TurnContext $context): TurnResult
    {
        return TurnResult::noReply();
    }
}
