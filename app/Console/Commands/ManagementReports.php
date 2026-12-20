<?php

namespace App\Console\Commands;

use App\Domain\Ai\Management\ManagementTriggers;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ane:gestao:relatorios')]
#[Description('Enfileira os relatórios periódicos devidos dos gerentes (D-121) e as verificações dos especialistas em modelos (D-161)')]
final class ManagementReports extends Command
{
    public function handle(TenantContext $tenants, ManagementTriggers $triggers): int
    {
        $total = 0;
        foreach (Tenant::query()->get() as $tenant) {
            $total += $tenants->runAs($tenant, fn (): int => $triggers->duePeriodic());
        }
        $this->info("Relatórios enfileirados: $total");

        return self::SUCCESS;
    }
}
