<?php

namespace App\Console;

use Illuminate\Support\Facades\Cache;

/** Batimento do scheduler (a cada minuto), lido pelo /api/health para detectar scheduler parado. */
final class SchedulerHeartbeat
{
    private const KEY = 'ane:scheduler:heartbeat';

    public static function beat(): void
    {
        Cache::put(self::KEY, now()->getTimestamp(), now()->addDay());
    }

    public static function last(): ?int
    {
        $value = Cache::get(self::KEY); // o cache em Redis devolve números como texto

        return is_numeric($value) ? (int) $value : null;
    }
}
