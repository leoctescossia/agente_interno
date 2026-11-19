<?php

namespace App\Jobs;

use App\Domain\Panel\DryRunner;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Context;

/** Executa um dry-run pedido no painel. Uma tentativa só: chamadas ao modelo custam. */
final class DryRunTurnJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 150;

    public int $tries = 1;

    public function __construct(public readonly string $tenantId, public readonly string $turnId)
    {
        $this->onQueue((string) config('ane.panel.dry_run_queue'));
    }

    public function handle(TenantContext $tenants, DryRunner $runner): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if ($tenant === null) {
            return;
        }

        Context::add(['tenant_id' => $tenant->id, 'turn_id' => $this->turnId, 'dry_run' => true]);
        $tenants->runAs($tenant, fn () => $runner->run($this->turnId));
    }
}
