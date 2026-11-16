<?php

namespace App\Domain\Flow\Calculators;

/**
 * Cálculo determinístico chamado pelo fluxo (`calc('nome', ...)` ou ação `calcular`). O LLM nunca calcula.
 * As calculadoras reais chegam com o fluxo comercial.
 */
interface Calculator
{
    public function name(): string;

    /** @param list<mixed> $arguments */
    public function calculate(array $arguments): mixed;
}
