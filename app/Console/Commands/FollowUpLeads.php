<?php

namespace App\Console\Commands;

use App\Domain\FollowUp\FollowUpPlanner;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ane:follow-up')]
#[Description('Procura os leads que não fecharam e despacha os contatos de follow-up vencidos')]
final class FollowUpLeads extends Command
{
    public function handle(TenantContext $tenants): int
    {
        foreach (Tenant::query()->where('status', 'active')->get() as $tenant) {
            $count = $tenants->runAs($tenant, fn () => app(FollowUpPlanner::class)->tick());
            if ($count > 0) {
                $this->info("{$tenant->slug}: $count contato(s) despachado(s)");
            }
        }

        return self::SUCCESS;
    }
}
