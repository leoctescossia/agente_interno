<?php

namespace App\Console\Commands;

use App\Domain\Conversation\Enums\TurnStatus;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Conversation\Turn\TurnScheduler;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Rede de segurança da fila: redespacha turnos prontos que não andaram (job perdido, Redis fora)
 * e turnos presos em "processing" (worker morreu). Reexecutar é seguro: o turno é idempotente.
 */
#[Signature('ane:sweep-turns {--grace=30 : segundos de tolerância após o prazo}')]
#[Description('Redespacha turnos atrasados ou órfãos')]
final class SweepTurns extends Command
{
    public function handle(TenantContext $tenants, TurnScheduler $scheduler): int
    {
        $grace = (int) $this->option('grace');
        $staleAfter = (int) config('ane.turn.stale_processing_s');

        $count = $tenants->runAsSystem(function () use ($scheduler, $grace, $staleAfter): int {
            $turns = Turn::query()
                ->where(fn ($q) => $q
                    ->where(fn ($q) => $q->where('status', TurnStatus::Collecting)
                        ->where('debounce_deadline', '<', now()->subSeconds($grace))
                        ->where(fn ($q) => $q->whereNull('not_before')->orWhere('not_before', '<', now()->subSeconds($grace))))
                    ->orWhere(fn ($q) => $q->where('status', TurnStatus::Processing)
                        ->where('started_at', '<', now()->subSeconds($staleAfter))))
                ->limit(500)
                ->get();

            foreach ($turns as $turn) {
                $scheduler->dispatch($turn);
            }

            return $turns->count();
        });

        if ($count > 0) {
            $this->info("Turnos redespachados: $count");
        }

        return self::SUCCESS;
    }
}
