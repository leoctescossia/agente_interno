<?php

namespace App\Domain\Support;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Lock nomeado de curta duração (uma execução por conversa).
 *
 * Preferencial: lock no Redis com dono e TTL. Contingência quando o Redis está fora:
 * advisory lock de sessão do PostgreSQL. A CORREÇÃO não depende deste lock (o commit do turno
 * é protegido por SELECT … FOR UPDATE); ele só evita trabalho duplicado em paralelo.
 */
final class ConversationLock
{
    public function acquire(string $name, string $owner, int $ttlSeconds): ?HeldLock
    {
        try {
            $store = Cache::store((string) config('ane.locks.store'))->getStore();
            if (! $store instanceof LockProvider) {
                throw new \LogicException('O cache configurado em ane.locks.store não suporta locks.');
            }
            $lock = $store->lock('ane:lock:'.$name, $ttlSeconds, $owner);

            return $lock->get() ? new HeldLock(fn () => $lock->release()) : null;
        } catch (Throwable $e) {
            Log::warning('lock.redis_indisponivel', ['lock' => $name, 'erro' => $e->getMessage()]);
        }

        return $this->acquireInPostgres($name);
    }

    private function acquireInPostgres(string $name): ?HeldLock
    {
        $row = DB::selectOne('select pg_try_advisory_lock(hashtextextended(?, 0)) as locked', [$name]);

        if (! $row->locked) {
            return null;
        }

        return new HeldLock(fn () => DB::selectOne('select pg_advisory_unlock(hashtextextended(?, 0))', [$name]), 'postgres');
    }
}
