<?php

namespace App\Http\Api\V1\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

/** Healthcheck sem autenticação. Não expõe detalhes de erro. */
final class HealthController
{
    public function __invoke(): JsonResponse
    {
        $checks = [
            'postgres' => $this->check(fn () => DB::select('select 1')),
            'redis' => $this->check(fn () => Redis::connection()->ping()),
        ];

        $status = match (true) {
            $checks['postgres'] === 'fail' => 'down',
            in_array('fail', $checks, true) => 'degraded',
            default => 'ok',
        };

        return new JsonResponse(['status' => $status, 'checks' => $checks], $status === 'ok' ? 200 : 503);
    }

    private function check(callable $probe): string
    {
        try {
            $probe();

            return 'ok';
        } catch (Throwable) {
            return 'fail';
        }
    }
}
