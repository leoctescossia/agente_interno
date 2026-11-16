<?php

namespace App\Domain\Llm;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Disjuntor por modelo (contadores no Redis). Aberto → as chamadas falham na hora e o
 * modelo de contingência do slot é usado, se houver. Sem Redis, o disjuntor fica fechado.
 */
final class CircuitBreaker
{
    public function isOpen(string $model): bool
    {
        try {
            return Cache::has('ane:cb:open:'.$model);
        } catch (Throwable) {
            return false;
        }
    }

    public function recordFailure(string $model): void
    {
        try {
            $key = 'ane:cb:fail:'.$model;
            $window = (int) config('ane.llm.circuit_breaker.window_s');
            Cache::add($key, 0, $window);
            $failures = (int) Cache::increment($key);

            if ($failures >= (int) config('ane.llm.circuit_breaker.failures')) {
                Cache::put('ane:cb:open:'.$model, true, (int) config('ane.llm.circuit_breaker.open_s'));
                Cache::forget($key);
                Log::warning('llm.disjuntor_aberto', ['modelo' => $model]);
            }
        } catch (Throwable) {
            // sem Redis: sem disjuntor
        }
    }

    public function recordSuccess(string $model): void
    {
        try {
            Cache::forget('ane:cb:fail:'.$model);
        } catch (Throwable) {
        }
    }
}
