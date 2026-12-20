<?php

namespace App\Jobs;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\ModelExpert\ModelExpert;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Context;

/** O especialista em modelos confere o modelo de todos os agentes: verificação periódica ou pedido manual (D-161). */
final class ModelExpertRunJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 1;

    public function __construct(
        public readonly string $tenantId,
        public readonly string $expertId,
        public readonly string $trigger,
        public readonly ?string $request = null,
    ) {
        $this->onConnection('redis-long')->onQueue('long');
    }

    public function handle(TenantContext $tenants, ModelExpert $expert): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if ($tenant === null) {
            return;
        }
        Context::add(['tenant_id' => $tenant->id, 'expert_id' => $this->expertId]);
        $tenants->runAs($tenant, function () use ($expert): void {
            $agent = Agent::query()->active()->with('publishedVersion')->find($this->expertId);
            if ($agent !== null && $agent->publishedVersion !== null && Agent::supervisionSettings($agent->publishedVersion->settings)['nivel'] === Agent::LEVEL_MODEL_EXPERT) {
                $expert->run($agent, $this->trigger, null, $this->request);
            }
        });
    }
}
