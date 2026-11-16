<?php

namespace App\Domain\Flow\Interpretation;

use App\Domain\Conversation\Turn\TurnContext;
use App\Domain\Flow\CompiledFlow;
use App\Domain\Flow\ParameterSnapshot;
use App\Domain\Memory\ConversationState;

final readonly class InterpretRequest
{
    public function __construct(
        public TurnContext $turn,
        public CompiledFlow $flow,
        public ConversationState $state,
        public ParameterSnapshot $parameters,
        /** @var list<array<string, mixed>> resumo da mídia do turno (sem dados pessoais) */
        public array $mediaSummary = [],
    ) {}
}
