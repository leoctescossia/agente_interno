<?php

namespace App\Domain\Flow;

use App\Domain\Flow\Expressions\ExpressionError;

/** Parâmetros resolvidos para um turno (imutável; gravado no turno para auditoria e reprodução). */
final readonly class ParameterSnapshot
{
    /** @param array<string, mixed> $values */
    public function __construct(public array $values) {}

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->values);
    }

    public function get(string $key): mixed
    {
        if (! $this->has($key)) {
            throw new ExpressionError("Parâmetro não declarado: $key");
        }

        return $this->values[$key];
    }
}
