<?php

namespace App\Domain\Flow\Calculators;

use App\Domain\Flow\Expressions\ExpressionError;

final class CalculatorRegistry
{
    /** @var array<string, Calculator> */
    private array $calculators = [];

    /** @param iterable<Calculator> $calculators */
    public function __construct(iterable $calculators = [])
    {
        foreach ($calculators as $calculator) {
            $this->register($calculator);
        }
    }

    public function register(Calculator $calculator): void
    {
        $this->calculators[$calculator->name()] = $calculator;
    }

    public function has(string $name): bool
    {
        return isset($this->calculators[$name]);
    }

    /** @param list<mixed> $arguments */
    public function calculate(string $name, array $arguments): mixed
    {
        $calculator = $this->calculators[$name] ?? throw new ExpressionError("Calculadora não registrada: $name");

        return $calculator->calculate($arguments);
    }
}
