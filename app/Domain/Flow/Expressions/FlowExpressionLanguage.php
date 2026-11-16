<?php

namespace App\Domain\Flow\Expressions;

use Symfony\Component\ExpressionLanguage\ExpressionLanguage;

/**
 * ExpressionLanguage SEM as funções embutidas (constant, enum, min, max): só as funções
 * em lista branca registradas pelo ExpressionEvaluator. Nunca usa eval.
 */
final class FlowExpressionLanguage extends ExpressionLanguage
{
    protected function registerFunctions(): void
    {
        // intencionalmente vazio
    }
}
