<?php

namespace App\Http\Api\V1\Controllers;

use App\Console\SchedulerHeartbeat;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Healthcheck sem autenticação. Não expõe detalhes de erro.
 *
 * - postgres fora → down (503); redis fora, fila atrasada ou scheduler parado → degraded (503).
 * - filas: idade do job mais antigo pendente (sem os agendados) acima de ane.health.queue_lag_s → `atrasada`.
 * - scheduler: último batimento mais velho que ane.health.scheduler_stale_s → `parado`; sem batimento ainda → `desconhecido`
 *   (não degrada: acontece no primeiro minuto depois de subir).
 * - tempo_real (só com BROADCAST_CONNECTION=reverb): Reverb fora → `fora`. Informativo, não degrada: sem ele o painel
 *   perde só a atualização ao vivo e os turnos seguem.
 */
final class HealthController
{
    public function __invoke(): JsonResponse
    {
        $checks = [
            'postgres' => $this->check(fn () => DB::select('select 1')),
            'redis' => $this->check(fn () => Redis::connection()->ping()),
        ];

        if ($checks['redis'] === 'ok') {
            $checks['filas'] = $this->check(fn () => $this->queues());
            $checks['scheduler'] = $this->check(fn () => $this->scheduler());
        }

        $blocking = $checks;
        if (config('broadcasting.default') === 'reverb') {
            $checks['tempo_real'] = $this->reverb();
        }

        $status = match (true) {
            $checks['postgres'] !== 'ok' => 'down',
            count(array_diff($blocking, ['ok', 'desconhecido'])) > 0 => 'degraded',
            default => 'ok',
        };

        return new JsonResponse(['status' => $status, 'checks' => $checks], $status === 'ok' ? 200 : 503);
    }

    private function queues(): string
    {
        $redis = Redis::connection((string) config('queue.connections.redis.connection', 'default'));
        /** @var array<string, int> $limits */
        $limits = config('ane.health.queue_lag_s');

        foreach ($limits as $queue => $maxLag) {
            $payload = $redis->command('lindex', ['queues:'.$queue, 0]);
            $createdAt = is_string($payload) ? (json_decode($payload, true)['createdAt'] ?? null) : null;
            if (is_int($createdAt) && now()->getTimestamp() - $createdAt > $maxLag) {
                return 'atrasada';
            }
        }

        return 'ok';
    }

    private function scheduler(): string
    {
        $last = SchedulerHeartbeat::last();
        if ($last === null) {
            return 'desconhecido';
        }

        return now()->getTimestamp() - $last > (int) config('ane.health.scheduler_stale_s') ? 'parado' : 'ok';
    }

    private function reverb(): string
    {
        $host = (string) config('broadcasting.connections.reverb.options.host');
        $port = (int) config('broadcasting.connections.reverb.options.port');
        $socket = $host !== '' ? @fsockopen($host, $port, $code, $message, 1) : false;
        if (is_resource($socket)) {
            fclose($socket);

            return 'ok';
        }

        return 'fora';
    }

    /** @param callable(): (string|mixed) $probe */
    private function check(callable $probe): string
    {
        try {
            $result = $probe();

            return is_string($result) ? $result : 'ok';
        } catch (Throwable) {
            return 'fail';
        }
    }
}
