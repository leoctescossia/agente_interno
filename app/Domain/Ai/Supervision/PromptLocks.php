<?php

namespace App\Domain\Ai\Supervision;

/**
 * Trechos fixos do prompt de um atendente (D-138): o que fica entre uma linha `[FIXO]` e uma linha
 * `[/FIXO]` o supervisor não pode alterar. As marcações saem do prompt antes de ir ao modelo.
 */
final class PromptLocks
{
    public const OPEN = '[FIXO]';

    public const CLOSE = '[/FIXO]';

    private const LINE = '/^[ \t]*\[\/?FIXO\][ \t]*\R?/mu';

    /** O prompt sem as linhas de marcação, como o atendente o recebe. */
    public static function strip(string $prompt): string
    {
        return str_contains($prompt, '[FIXO]') || str_contains($prompt, '[/FIXO]')
            ? (string) preg_replace(self::LINE, '', $prompt)
            : $prompt;
    }

    public static function hasMarker(string $text): bool
    {
        return str_contains($text, self::OPEN) || str_contains($text, self::CLOSE);
    }

    /**
     * Intervalos [início, fim) em bytes protegidos, das marcações inclusive. Uma `[FIXO]` sem
     * fechamento protege até o fim do prompt.
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function ranges(string $prompt): array
    {
        $ranges = [];
        $offset = 0;
        while (($start = strpos($prompt, self::OPEN, $offset)) !== false) {
            $close = strpos($prompt, self::CLOSE, $start);
            $end = $close === false ? strlen($prompt) : $close + strlen(self::CLOSE);
            $ranges[] = [$start, $end];
            $offset = $end;
        }

        return $ranges;
    }

    /** O trecho [início, fim) encosta em algum trecho fixo? */
    public static function touches(string $prompt, int $start, int $end): bool
    {
        foreach (self::ranges($prompt) as [$from, $to]) {
            if ($start < $to && $end > $from) {
                return true;
            }
        }

        return false;
    }
}
