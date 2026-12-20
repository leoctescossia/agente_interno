<?php

namespace App\Jobs;

use App\Domain\Ai\Team\MeetingRoom;
use App\Domain\Ai\Team\Models\TeamMeeting;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Context;
use Throwable;

/** Conduz uma reunião de equipe já aberta pela agenda ou pelo painel (D-148). */
final class TeamMeetingJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 1;

    public function __construct(public readonly string $tenantId, public readonly string $meetingId)
    {
        $this->onConnection('redis-long')->onQueue('long');
    }

    public function handle(TenantContext $tenants): void
    {
        $this->inTenant($tenants, function (TeamMeeting $meeting): void {
            app(MeetingRoom::class)->hold($meeting);
        });
    }

    public function failed(?Throwable $e): void
    {
        $this->inTenant(app(TenantContext::class), fn (TeamMeeting $meeting) => app(MeetingRoom::class)->fail($meeting, 'Falha inesperada: '.($e?->getMessage() ?? 'sem detalhe')));
    }

    private function inTenant(TenantContext $tenants, \Closure $run): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if ($tenant === null) {
            return;
        }
        Context::add(['tenant_id' => $tenant->id, 'meeting_id' => $this->meetingId]);
        $tenants->runAs($tenant, function () use ($run): void {
            $meeting = TeamMeeting::query()->where('status', TeamMeeting::RUNNING)->find($this->meetingId);
            if ($meeting !== null) {
                $run($meeting);
            }
        });
    }
}
