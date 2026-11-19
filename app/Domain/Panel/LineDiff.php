<?php

namespace App\Domain\Panel;

/** Diff de linhas (LCS) para comparar versões de fluxo no painel. Arquivos de fluxo têm poucas centenas de linhas. */
final class LineDiff
{
    /**
     * @return list<array{op: string, line: string}> op: ' ' igual, '-' removida, '+' adicionada
     */
    public static function compute(string $old, string $new): array
    {
        $a = explode("\n", str_replace("\r\n", "\n", $old));
        $b = explode("\n", str_replace("\r\n", "\n", $new));
        $n = count($a);
        $m = count($b);

        // Tabela de LCS de baixo para cima.
        $lcs = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $lcs[$i][$j] = $a[$i] === $b[$j] ? $lcs[$i + 1][$j + 1] + 1 : max($lcs[$i + 1][$j], $lcs[$i][$j + 1]);
            }
        }

        $out = [];
        $i = $j = 0;
        while ($i < $n && $j < $m) {
            if ($a[$i] === $b[$j]) {
                $out[] = ['op' => ' ', 'line' => $a[$i++]];
                $j++;
            } elseif ($lcs[$i + 1][$j] >= $lcs[$i][$j + 1]) {
                $out[] = ['op' => '-', 'line' => $a[$i++]];
            } else {
                $out[] = ['op' => '+', 'line' => $b[$j++]];
            }
        }
        while ($i < $n) {
            $out[] = ['op' => '-', 'line' => $a[$i++]];
        }
        while ($j < $m) {
            $out[] = ['op' => '+', 'line' => $b[$j++]];
        }

        return $out;
    }

    /** Diff unificado com $context linhas em volta de cada mudança. */
    public static function unified(string $old, string $new, int $context = 3): string
    {
        $ops = self::compute($old, $new);
        $show = [];
        foreach ($ops as $k => $op) {
            if ($op['op'] !== ' ') {
                for ($c = max(0, $k - $context); $c <= min(count($ops) - 1, $k + $context); $c++) {
                    $show[$c] = true;
                }
            }
        }
        if ($show === []) {
            return '(sem diferenças)';
        }

        $lines = [];
        $last = -2;
        foreach ($ops as $k => $op) {
            if (! isset($show[$k])) {
                continue;
            }
            if ($k !== $last + 1) {
                $lines[] = '@@';
            }
            $lines[] = $op['op'].' '.$op['line'];
            $last = $k;
        }

        return implode("\n", $lines);
    }
}
