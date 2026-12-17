<?php

namespace App\Jobs;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Management\Manager;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Context;

/** Um gerente analisa a operação: relatório periódico, erro repetido de um agente ou pedido manual (D-121). */
final class ManagerRunJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 1;

    public function __construct(
        public readonly string $tenantId,
        public readonly string $managerId,
        public readonly string $trigger,
        public readonly ?string $focusAgentId = null,
        public readonly ?string $request = null,
    ) {
        $this->onConnection('redis-long')->onQueue('long');
    }

    public function handle(TenantContext $tenants, Manager $manager): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if ($tenant === null) {
            return;
        }
        Context::add(['tenant_id' => $tenant->id, 'manager_id' => $this->managerId]);
        $tenants->runAs($tenant, function () use ($manager): void {
            $agent = Agent::query()->active()->with('publishedVersion')->find($this->managerId);
            if ($agent !== null && $agent->publishedVersion !== null && Agent::supervisionSettings($agent->publishedVersion->settings)['nivel'] === Agent::LEVEL_MANAGER) {
                $manager->run($agent, $this->trigger, $this->focusAgentId, null, $this->request);
            }
        });
    }
}
