<?php

namespace App\Domain\Panel;

/** Formatação para exibição no painel. */
final class PanelFormat
{
    /** Custo em micro-USD → "US$ 0,0123 · R$ 0,06" (taxa em ane.panel.usd_brl). */
    public static function cost(?int $micros): string
    {
        if ($micros === null) {
            return '—';
        }
        $usd = $micros / 1_000_000;
        $brl = $usd * (float) config('ane.panel.usd_brl');

        return 'US$ '.number_format($usd, 4, ',', '.').' · R$ '.number_format($brl, 2, ',', '.');
    }

    public static function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
