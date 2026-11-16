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
    ) {}
}
