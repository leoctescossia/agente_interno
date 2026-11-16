<?php

namespace App\Domain\Support\Validators;

/** CNPJ numérico e alfanumérico (12 posições alfanuméricas + 2 dígitos verificadores numéricos). */
final class Cnpj
{
    public static function normalize(string $value): string
    {
        return (string) preg_replace('/[^0-9A-Z]/', '', strtoupper($value));
    }

    public static function isValid(string $value): bool
    {
        $cnpj = self::normalize($value);
        if (preg_match('/^[0-9A-Z]{12}\d{2}$/', $cnpj) !== 1 || preg_match('/^(\d)\1{13}$/', $cnpj) === 1) {
            return false;
        }

        foreach ([12, 13] as $length) {
            $weights = $length === 12 ? [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2] : [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];
            $sum = 0;
            for ($i = 0; $i < $length; $i++) {
                $sum += (ord($cnpj[$i]) - 48) * $weights[$i];
            }
            $digit = $sum % 11 < 2 ? 0 : 11 - $sum % 11;
            if ((int) $cnpj[$length] !== $digit) {
                return false;
            }
        }

        return true;
    }
}
