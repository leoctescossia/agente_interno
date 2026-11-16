<?php

namespace App\Domain\Flow\Engine;

use App\Domain\Flow\Interpretation\Interpretation;
use Illuminate\Support\Carbon;

final readonly class TurnInput
{
    /**
     * @param  array<int, string>  $messageIdsBySeq  seq => id da mensagem (para mensagem_origem dos campos)
     * @param  list<array<string, mixed>>  $mediaEvents  eventos da análise de mídia (Fase 5)
     */
    public function __construct(
        public Interpretation $interpretation,
        public Carbon $now,
        public array $messageIdsBySeq = [],
        public array $mediaEvents = [],
        public ?int $tempoInativoS = null,
    ) {}
}
