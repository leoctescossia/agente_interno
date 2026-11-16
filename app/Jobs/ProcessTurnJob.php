<?php

namespace App\Jobs;

use App\Domain\Conversation\Turn\TurnOrchestrator;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Context;

/**
 * Executa um turno. Seguro para rodar mais de uma vez: turnos finais viram no-op,
 * e todo efeito acontece no commit atômico.
 */
final class ProcessTurnJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 150;

    public function __construct(
        public readonly string $tenantId,
        public readonly string $turnId,
        public readonly ?string $scheduledFor = null,
    ) {
        $this->onQueue((string) config('ane.turn.queue'));
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(6);
    }

    public function handle(TenantContext $tenants, TurnOrchestrator $orchestrator): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if ($tenant === null) {
            return;
        }

        Context::add(['tenant_id' => $tenant->id, 'turn_id' => $this->turnId]);

        $release = $tenants->runAs($tenant, fn () => $orchestrator->run(
            $this->turnId,
            $this->scheduledFor !== null ? Carbon::parse($this->scheduledFor) : null,
        ));

        if ($release !== null) {
            $this->release($release);
        }
    }
}
