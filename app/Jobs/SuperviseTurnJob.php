<?php

namespace App\Jobs;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Runtime\Models\Execution;
use App\Domain\Ai\Runtime\Models\ExecutionStep;
use App\Domain\Ai\Supervision\Supervisor;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Depois de um turno confirmado: cada agente de supervisão que supervisiona algum agente que
 * trabalhou no turno revisa a execução (na amostragem configurada). D-120.
 */
final class SuperviseTurnJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 1;

    public function __construct(public readonly string $tenantId, public readonly string $executionId)
    {
        $this->onQueue('default');
    }

    public function handle(TenantContext $tenants, Supervisor $supervisor): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if ($tenant === null) {
            return;
        }
        Context::add(['tenant_id' => $tenant->id, 'execution_id' => $this->executionId]);

        $tenants->runAs($tenant, function () use ($supervisor): void {
            $execution = Execution::query()->find($this->executionId);
            if ($execution === null || $execution->dry_run || ! in_array($execution->status, [Execution::OK, Execution::NO_REPLY], true)) {
                return;
            }
            foreach (self::supervisorsFor($execution) as $agent) {
                try {
                    $supervisor->review($agent, $execution);
                } catch (Throwable $e) {
                    Log::warning('supervisao.falhou', ['supervisor' => $agent->key, 'erro' => $e->getMessage()]);
                }
            }
        });
    }

    /**
     * Supervisores publicados que supervisionam alguém desta execução, sorteados pela amostragem.
     *
     * @return list<Agent>
     */
    public static function supervisorsFor(Execution $execution): array
    {
        $worked = ExecutionStep::query()->where('execution_id', $execution->id)->whereNotNull('agent_id')->distinct()->pluck('agent_id')->all();
        if ($worked === []) {
            return [];
        }
        $out = [];
        $candidates = Agent::query()->active()->where('kind', Agent::KIND_SUPERVISION)->whereNotNull('published_version_id')
            ->with('publishedVersion')->orderBy('name')->get();
        foreach ($candidates as $agent) {
            $settings = Agent::supervisionSettings($agent->publishedVersion->settings ?? []);
            if (array_intersect($settings['supervisiona'], $worked) === []) {
                continue;
            }
            if ($settings['amostragem'] < 100 && random_int(1, 100) > $settings['amostragem']) {
                continue;
            }
            $out[] = $agent;
        }

        return $out;
    }
}
