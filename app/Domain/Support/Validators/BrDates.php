<?php

namespace App\Domain\Support\Validators;

use Illuminate\Support\Carbon;

/** Datas no formato brasileiro e mês de referência (MM/AAAA, MÊS/AAAA, "outubro de 2026"). */
final class BrDates
{
    private const MONTHS = ['jan' => 1, 'fev' => 2, 'mar' => 3, 'abr' => 4, 'mai' => 5, 'jun' => 6, 'jul' => 7, 'ago' => 8, 'set' => 9, 'out' => 10, 'nov' => 11, 'dez' => 12];

    public static function date(?string $value): ?Carbon
    {
        if ($value === null || preg_match('#(\d{1,2})[/.-](\d{1,2})[/.-](\d{2,4})#', $value, $m) !== 1) {
            return null;
        }
        $year = (int) $m[3] < 100 ? 2000 + (int) $m[3] : (int) $m[3];
        if (! checkdate((int) $m[2], (int) $m[1], $year)) {
            return null;
        }

        return Carbon::create($year, (int) $m[2], (int) $m[1])?->startOfDay();
    }

    /** Primeiro dia do mês de referência. */
    public static function month(?string $value): ?Carbon
    {
        if ($value === null) {
            return null;
        }
        $text = mb_strtolower(trim($value));

        if (preg_match('#^(\d{1,2})\s*[/.-]\s*(\d{2,4})$#', $text, $m) === 1) {
            $month = (int) $m[1];
            $year = (int) $m[2] < 100 ? 2000 + (int) $m[2] : (int) $m[2];
        } elseif (preg_match('#^([a-zç]{3})[a-zç]*\.?\s*(?:/|de|-)?\s*(\d{2,4})$#u', $text, $m) === 1 && isset(self::MONTHS[$m[1]])) {
            $month = self::MONTHS[$m[1]];
            $year = (int) $m[2] < 100 ? 2000 + (int) $m[2] : (int) $m[2];
        } else {
            return null;
        }

        return $month >= 1 && $month <= 12 ? Carbon::create($year, $month, 1)?->startOfDay() : null;
    }
}
