<?php

namespace Tests\Support;

use App\Domain\Flow\Interpretation\Interpretation;
use App\Domain\Flow\Interpretation\Interpreter;
use App\Domain\Flow\Interpretation\InterpretRequest;
use Closure;
use Throwable;

/** Interpretador roteirizado — SÓ PARA TESTES (o real, com LLM, chega na Fase 4). */
final class ScriptedInterpreter implements Interpreter
{
    /** @var list<InterpretRequest> */
    public array $requests = [];

    /** @param list<Interpretation|Throwable|Closure(InterpretRequest): Interpretation> $script */
    public function __construct(private array $script = []) {}

    public function push(Interpretation|Throwable|Closure $step): self
    {
        $this->script[] = $step;

        return $this;
    }

    public function interpret(InterpretRequest $request): Interpretation
    {
        $this->requests[] = $request;
        $step = array_shift($this->script) ?? Interpretation::fromArray(['classe_resposta' => 'neutra', 'confianca' => 0.9]);

        if ($step instanceof Throwable) {
            throw $step;
        }

        return $step instanceof Closure ? $step($request) : $step;
    }
}
