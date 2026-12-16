<?php

namespace App\Domain\Media;

use App\Domain\Support\Parameters\ParameterSnapshot;

/**
 * Conferência de nomes (§8.5): normaliza (minúsculas, sem acento, sem de/da/do/das/dos/e),
 * compara a sequência inteira (Jaro-Winkler) e o casamento de tokens (tolera nome do meio
 * ausente e abreviação). Só produz o resultado; quem decide é o fluxo.
 */
final class NameMatcher
{
    private const STOPWORDS = ['de', 'da', 'do', 'das', 'dos', 'e'];

    /** @return array{resultado: string, pontuacao: float} */
    public function compare(string $a, string $b, ParameterSnapshot $params): array
    {
        $ta = self::tokens($a);
        $tb = self::tokens($b);
        if ($ta === [] || $tb === []) {
            return ['resultado' => 'diferente', 'pontuacao' => 0.0];
        }

        $whole = self::jaroWinkler(implode(' ', $ta), implode(' ', $tb));
        $tokens = self::tokenScore($ta, $tb);
        // primeiro e último nome precisam bater para um resultado positivo
        $ends = self::sameToken($ta[0], $tb[0]) && self::sameToken(end($ta), end($tb));
        $score = round(max($whole, $tokens) * ($ends ? 1.0 : 0.8), 4);

        $result = match (true) {
            $score >= (float) $params->get('nomes.limiar_igual') => 'igual',
            $score >= (float) $params->get('nomes.limiar_provavelmente_igual') => 'provavelmente_igual',
            default => 'diferente',
        };

        return ['resultado' => $result, 'pontuacao' => $score];
    }

    /** @return list<string> */
    public static function tokens(string $name): array
    {
        $ascii = strtolower((string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name));
        $words = preg_split('/[^a-z]+/', $ascii, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter($words, fn ($w) => ! in_array($w, self::STOPWORDS, true)));
    }

    /**
     * Fração de tokens do nome MENOR que casam com algum token do maior (aceita abreviação "M" para "maria").
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private static function tokenScore(array $a, array $b): float
    {
        [$short, $long] = count($a) <= count($b) ? [$a, $b] : [$b, $a];
        $matched = 0.0;
        foreach ($short as $token) {
            $best = 0.0;
            foreach ($long as $other) {
                $best = max($best, strlen($token) === 1 || strlen($other) === 1
                    ? ($token[0] === $other[0] ? 0.9 : 0.0)
                    : self::jaroWinkler($token, $other));
            }
            $matched += $best;
        }
        // nome com partes faltando nunca chega a "igual" (no máximo "provavelmente_igual")
        $coverage = count($short) / count($long);

        return ($matched / count($short)) * (0.8 + 0.2 * $coverage);
    }

    private static function sameToken(string $a, string $b): bool
    {
        return strlen($a) === 1 || strlen($b) === 1 ? $a[0] === $b[0] : self::jaroWinkler($a, $b) >= 0.92;
    }

    public static function jaroWinkler(string $s1, string $s2): float
    {
        if ($s1 === $s2) {
            return 1.0;
        }
        $l1 = strlen($s1);
        $l2 = strlen($s2);
        if ($l1 === 0 || $l2 === 0) {
            return 0.0;
        }

        $range = max(0, intdiv(max($l1, $l2), 2) - 1);
        $m1 = array_fill(0, $l1, false);
        $m2 = array_fill(0, $l2, false);
        $matches = 0;
        for ($i = 0; $i < $l1; $i++) {
            for ($j = max(0, $i - $range); $j < min($l2, $i + $range + 1); $j++) {
                if (! $m2[$j] && $s1[$i] === $s2[$j]) {
                    $m1[$i] = $m2[$j] = true;
                    $matches++;
                    break;
                }
            }
        }
        if ($matches === 0) {
            return 0.0;
        }

        $transpositions = 0;
        $k = 0;
        for ($i = 0; $i < $l1; $i++) {
            if ($m1[$i]) {
                while (! $m2[$k]) {
                    $k++;
                }
                if ($s1[$i] !== $s2[$k]) {
                    $transpositions++;
                }
                $k++;
            }
        }

        $jaro = ($matches / $l1 + $matches / $l2 + ($matches - $transpositions / 2) / $matches) / 3;
        $prefix = 0;
        for ($i = 0; $i < min(4, $l1, $l2) && $s1[$i] === $s2[$i]; $i++) {
            $prefix++;
        }

        return $jaro + $prefix * 0.1 * (1 - $jaro);
    }
}
