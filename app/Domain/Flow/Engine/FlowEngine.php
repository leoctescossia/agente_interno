<?php

namespace App\Domain\Flow\Engine;

use App\Domain\Flow\Calculators\CalculatorRegistry;
use App\Domain\Flow\CompiledFlow;
use App\Domain\Flow\Expressions\ExpressionEvaluator;
use App\Domain\Flow\ParameterSnapshot;
use App\Domain\Memory\ConversationState;
use App\Domain\Memory\FieldValidator;
use App\Domain\Memory\StateMutator;

/**
 * Motor de fluxo: função determinística (fluxo, estado, entrada, parâmetros) → decisão.
 * Não chama o LLM e não grava nada (ARCHITECTURE §9).
 */
final class FlowEngine
{
    public function __construct(
        private readonly ExpressionEvaluator $expressions,
        private readonly StateMutator $mutator,
        private readonly FieldValidator $validator,
        private readonly CalculatorRegistry $calculators,
        private readonly MediaApplier $media,
    ) {}

    public function decide(CompiledFlow $flow, ConversationState $state, TurnInput $input, ParameterSnapshot $params): TurnDecision
    {
        return (new EngineRun($flow, $state, $input, $params, $this->expressions, $this->mutator, $this->validator, $this->calculators, $this->media))->run();
    }
}
