<?php

namespace App\Domain\Conversation\Enums;

enum TurnStatus: string
{
    /** Aberto, recebendo mensagens (debounce). */
    case Collecting = 'collecting';
    /** Em execução, intervalo de mensagens congelado. */
    case Processing = 'processing';
    /** Estado e resposta confirmados. */
    case Committed = 'committed';
    /** Substituído por um turno que inclui mensagens mais novas; não entrega nada. */
    case Superseded = 'superseded';
    /** Descartado (ex.: conversa passou para humano durante o turno). */
    case Discarded = 'discarded';

    public function isFinal(): bool
    {
        return in_array($this, [self::Committed, self::Superseded, self::Discarded], true);
    }
}
