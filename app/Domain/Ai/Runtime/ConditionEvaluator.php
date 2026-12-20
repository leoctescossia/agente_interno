<?php

namespace App\Domain\Ai\Runtime;

use App\Domain\Ai\Workflows\Graph;

/**
 * Nó Condição: a primeira regra verdadeira escolhe a saída (id da regra); nenhuma → `senao`.
 *
 * Campos: `etapa`, `acao` (última ação de agente), `agente` (responsável), `mensagem` (texto do
 * cliente no turno), `tem_midia`, `dados.<campo>`. O valor pode ser outro campo: `{{dados.<campo>}}`.
 * `parecido` compara nomes de pessoas (ex.: nome no documento × titular da fatura).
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
        if (is_string($expected) && preg_match('/^\{\{\s*dados\.([a-z0-9_]+)\s*\}\}$/', trim($expected), $ref) === 1) {
            $expected = $run->ws->field($ref[1])?->valor;
        }

        return match ($rule['operador'] ?? null) {
            'existe' => $actual !== null && $actual !== '' && $actual !== false,
            'nao_existe' => $actual === null || $actual === '' || $actual === false,
            'igual' => self::text($actual) === self::text($expected),
            'diferente' => self::text($actual) !== self::text($expected),
            'contem' => self::text($expected) !== '' && str_contains(self::text($actual), self::text($expected)),
            'maior' => is_numeric($actual) && is_numeric($expected) && (float) $actual > (float) $expected,
            'menor' => is_numeric($actual) && is_numeric($expected) && (float) $actual < (float) $expected,
            'parecido' => self::similarNames(self::text($actual), self::text($expected)),
            default => false,
        };
    }

    /**
     * Mesmo primeiro nome e mesmo último sobrenome, sem acento e sem partículas ("de", "da"...). Faturas
     * costumam abreviar o nome ("WILLIAM LOPES" × "WILLIAM DE SOUZA LOPES"): os do meio não contam.
     */
    public static function similarNames(string $a, string $b): bool
    {
        $words = function (string $name): array {
            $name = (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', mb_strtolower($name));
            $parts = preg_split('/[^a-z]+/', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];

            return array_values(array_filter($parts, fn (string $w) => ! in_array($w, ['de', 'da', 'do', 'das', 'dos', 'e'], true)));
        };
        [$x, $y] = [$words($a), $words($b)];
        if (count($x) < 2 || count($y) < 2) {
            return false;
        }

        return $x[0] === $y[0] && end($x) === end($y);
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
