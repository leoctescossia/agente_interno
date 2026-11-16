<?php

namespace Tests\Support;

use App\Domain\Conversation\Turn\TurnContext;
use App\Domain\Conversation\Turn\TurnHandler;
use App\Domain\Conversation\Turn\TurnResult;
use Closure;

/**
 * Handler de turno roteirizado — SÓ PARA TESTES. Cada chamada consome o próximo passo do roteiro
 * (TurnResult, exceção, ou closure que recebe o contexto).
 */
final class ScriptedTurnHandler implements TurnHandler
{
    /** @var list<TurnContext> */
    public array $calls = [];

    /** @param list<TurnResult|\Throwable|Closure(TurnContext): TurnResult> $script */
    public function __construct(private array $script = []) {}

    public function push(TurnResult|\Throwable|Closure $step): self
    {
        $this->script[] = $step;

        return $this;
    }

    public function handle(TurnContext $context): TurnResult
    {
        $this->calls[] = $context;
        $step = array_shift($this->script) ?? TurnResult::noReply();

        if ($step instanceof \Throwable) {
            throw $step;
        }

        return $step instanceof Closure ? $step($context) : $step;
    }
}
