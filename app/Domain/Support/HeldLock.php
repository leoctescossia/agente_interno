<?php

namespace App\Domain\Support;

use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

final class HeldLock
{
    private bool $released = false;

    public function __construct(private readonly Closure $releaser, public readonly string $backend = 'redis') {}

    public function release(): void
    {
        if ($this->released) {
            return;
        }
        $this->released = true;

        try {
            ($this->releaser)();
        } catch (Throwable $e) {
            // O TTL (Redis) ou o fim da sessão (Postgres) libera o lock de qualquer forma.
            Log::warning('lock.falha_ao_liberar', ['backend' => $this->backend, 'erro' => $e->getMessage()]);
        }
    }
}
