<?php

namespace App\Domain\Support\Parameters;

use InvalidArgumentException;

/**
 * Parâmetros resolvidos para um turno (imutável; gravado no turno para auditoria e reprodução):
 * padrões do núcleo (`ane.parameters`) + valores do fluxo publicado.
 */
final readonly class ParameterSnapshot
{
    /** @param array<string, mixed> $values */
    public function __construct(public array $values) {}

    public static function defaults(): self
    {
        return new self((array) config('ane.parameters'));
    }

    /** @param array<string, mixed> $overrides só chaves conhecidas; valores nulos mantêm o padrão */
    public static function with(array $overrides): self
    {
        $values = (array) config('ane.parameters');
        foreach ($overrides as $key => $value) {
            if (array_key_exists($key, $values) && $value !== null) {
                $values[$key] = $value;
            }
        }

        return new self($values);
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->values);
    }

    public function get(string $key): mixed
    {
        if (! $this->has($key)) {
            throw new InvalidArgumentException("Parâmetro não declarado: $key");
        }

        return $this->values[$key];
    }
}
