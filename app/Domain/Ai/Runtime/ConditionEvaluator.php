<?php

namespace App\Domain\Ai\Runtime;

use App\Domain\Ai\Workflows\Graph;

/**
 * Nó Condição: a primeira regra verdadeira escolhe a saída (id da regra); nenhuma → `senao`.
 *
 * Campos: `etapa`, `acao` (última ação de agente), `agente` (responsável), `mensagem` (texto do
 * cliente no turno), `tem_midia`, `dados.<campo>`.
 */
final class ConditionEvaluator
{
    /** @param array<string, mixed> $data dados do nó */
    public function choose(array $data, RunState $run): string
    {
        foreach ((array) ($data['regras'] ?? []) as $rule) {
            if (is_array($rule) && is_string($rule['id'] ?? null) && $this->matches($rule, $run)) {
                return $rule['id'];
            }
        }

        return Graph::ELSE;
    }

    /** @param array<string, mixed> $rule */
    private function matches(array $rule, RunState $run): bool
    {
        $field = (string) ($rule['campo'] ?? '');
        $actual = match (true) {
            $field === 'etapa' => $run->etapa(),
            $field === 'acao' => $run->lastAction,
            $field === 'agente' => $run->responsible(),
            $field === 'mensagem' => $run->clientText,
            $field === 'tem_midia' => $run->media !== [],
            str_starts_with($field, 'dados.') => $run->ws->field(substr($field, 6))?->valor,
            default => null,
        };
        $expected = $rule['valor'] ?? null;

        return match ($rule['operador'] ?? null) {
            'existe' => $actual !== null && $actual !== '' && $actual !== false,
            'nao_existe' => $actual === null || $actual === '' || $actual === false,
            'igual' => self::text($actual) === self::text($expected),
            'diferente' => self::text($actual) !== self::text($expected),
            'contem' => self::text($expected) !== '' && str_contains(self::text($actual), self::text($expected)),
            'maior' => is_numeric($actual) && is_numeric($expected) && (float) $actual > (float) $expected,
            'menor' => is_numeric($actual) && is_numeric($expected) && (float) $actual < (float) $expected,
            default => false,
        };
    }

    private static function text(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'sim' : 'nao',
            is_scalar($value) => mb_strtolower(trim((string) $value)),
            default => '',
        };
    }
}
