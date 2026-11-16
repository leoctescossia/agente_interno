<?php

namespace App\Domain\Conversation\Turn;

/**
 * Passos 3 a 8 do pipeline (mídia, contexto, interpretação, motor, resposta, validação).
 *
 * Regra: NÃO grava estado nenhum. Tudo o que o turno decide volta em TurnResult e é
 * confirmado pelo TurnOrchestrator numa única transação. Falha recuperável → TurnFailed.
 */
interface TurnHandler
{
    /** @throws TurnFailed */
    public function handle(TurnContext $context): TurnResult;
}
