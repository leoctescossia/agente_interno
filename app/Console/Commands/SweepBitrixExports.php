<?php

namespace App\Console\Commands;

use App\Domain\Bitrix\BitrixExports;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ane:sweep-bitrix')]
#[Description('Retoma os envios ao Bitrix24 que ficaram pelo caminho')]
final class SweepBitrixExports extends Command
{
    public function handle(TenantContext $tenants, BitrixExports $exports): int
    {
        foreach (Tenant::query()->where('status', 'active')->get() as $tenant) {
            $count = $tenants->runAs($tenant, fn () => $exports->sweep());
            if ($count > 0) {
                $this->info("{$tenant->slug}: $count envio(s) retomado(s)");
            }
        }

        return self::SUCCESS;
    }
}
