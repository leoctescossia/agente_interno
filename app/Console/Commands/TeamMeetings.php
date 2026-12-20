<?php

namespace App\Console\Commands;

use App\Domain\Ai\Team\MeetingScheduler;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ane:equipe:reunioes')]
#[Description('Começa a próxima reunião de equipe devida e registra as perdidas (D-148)')]
final class TeamMeetings extends Command
{
    public function handle(TenantContext $tenants): int
    {
        foreach (Tenant::query()->where('status', 'active')->get() as $tenant) {
            $meeting = $tenants->runAs($tenant, fn () => app(MeetingScheduler::class)->tick());
            if ($meeting !== null) {
                $this->info("Reunião iniciada: {$meeting->kind} ({$meeting->id})");
            }
        }

        return self::SUCCESS;
    }
}
