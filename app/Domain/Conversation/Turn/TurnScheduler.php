<?php

namespace App\Domain\Conversation\Turn;

use App\Domain\Conversation\Models\Turn;
use App\Domain\Tenancy\Models\Tenant;
use App\Jobs\ProcessTurnJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Debounce: prazo = min(última mensagem + janela, primeira mensagem + espera máxima).
 */
final class TurnScheduler
{
    public function deadline(Tenant $tenant, Carbon $firstMessageAt, Carbon $lastMessageAt): Carbon
    {
        $window = (int) $tenant->setting('debounce.window_ms');
        $maxWait = (int) $tenant->setting('debounce.max_wait_ms');

        $byWindow = $lastMessageAt->copy()->addMilliseconds($window);
        $byMaxWait = $firstMessageAt->copy()->addMilliseconds($maxWait);

        return $byWindow->lessThan($byMaxWait) ? $byWindow : $byMaxWait;
    }

    /**
     * Agenda a execução do turno para quando ele estiver pronto. Falha ao enfileirar (Redis fora)
     * não é erro: o turno está no PostgreSQL e o TurnSweeper o despacha quando a fila voltar.
     */
    public function dispatch(Turn $turn): void
    {
        $readyAt = $turn->readyAt();

        try {
            // A fila do Redis agenda em segundos inteiros: arredondar PARA CIMA evita que o job chegue
            // antes do prazo e precise ser reagendado (o que somaria mais um segundo de latência).
            $delay = $readyAt->isFuture() ? $readyAt->copy()->addSecond()->startOfSecond() : null;

            ProcessTurnJob::dispatch($turn->tenant_id, $turn->id, $readyAt->toIso8601ZuluString('millisecond'))
                ->delay($delay);
        } catch (Throwable $e) {
            Log::warning('turno.falha_ao_enfileirar', ['turn_id' => $turn->id, 'erro' => $e->getMessage()]);
        }
    }
}
