<?php

namespace App\Jobs;

use App\Domain\Ai\Team\DeliriumDoctor;
use App\Domain\Ai\Team\Models\AgentAlert;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Context;
use Throwable;

/** Analisa a causa de um aviso de delírio e propõe a correção (D-152). */
final class DeliriumAnalysisJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 1;

    public function __construct(public readonly string $tenantId, public readonly string $alertId)
    {
        $this->onConnection('redis-long')->onQueue('long');
    }

    public function handle(TenantContext $tenants): void
    {
        $this->inTenant($tenants, function (AgentAlert $alert): void {
            app(DeliriumDoctor::class)->diagnose($alert);
        });
    }

    public function failed(?Throwable $e): void
    {
        $this->inTenant(app(TenantContext::class), fn (AgentAlert $alert) => DeliriumDoctor::fail($alert, 'Falha inesperada: '.($e?->getMessage() ?? 'sem detalhe')));
    }

    private function inTenant(TenantContext $tenants, \Closure $run): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if ($tenant === null) {
            return;
        }
        Context::add(['tenant_id' => $tenant->id, 'alert_id' => $this->alertId]);
        $tenants->runAs($tenant, function () use ($run): void {
            $alert = AgentAlert::query()->where('analysis_status', AgentAlert::ANALYZING)->find($this->alertId);
            if ($alert !== null) {
                $run($alert);
            }
        });
    }
}
