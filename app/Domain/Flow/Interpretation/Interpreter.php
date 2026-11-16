<?php

namespace App\Domain\Flow\Interpretation;

use App\Domain\Conversation\Turn\TurnFailed;

/**
 * Interpreta as mensagens do turno. Implementação real (LLM com JSON Schema) na Fase 4.
 * Falha do modelo → TurnFailed (o fluxo não avança).
 */
interface Interpreter
{
    /** @throws TurnFailed */
    public function interpret(InterpretRequest $request): Interpretation;
}
