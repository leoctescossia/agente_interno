<?php

namespace App\Domain\Flow\Expressions;

/** Resultado da análise estática de uma expressão (feita na compilação do fluxo). */
final class ExpressionInfo
{
    /** @var list<string> */
    public array $errors = [];

    /** @var list<string> */
    public array $params = [];

    /** @var list<string> */
    public array $calculators = [];

    /** @var list<string> */
    public array $dadosFields = [];

    /** @var list<string> */
    public array $estadoFields = [];
}
