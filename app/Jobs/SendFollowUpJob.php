<?php

namespace App\Jobs;

use App\Domain\FollowUp\FollowUp;
use App\Domain\FollowUp\FollowUpSender;
use App\Domain\Support\ConversationLock;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Context;

/** Um contato de follow-up. Sem nova tentativa na fila: o próximo ciclo do agendador decide de novo. */
final class SendFollowUpJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public readonly string $tenantId, public readonly string $followUpId)
    {
        $this->onConnection('redis-long')->onQueue('long');
    }

    public function handle(TenantContext $tenants, FollowUpSender $sender, ConversationLock $locks): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if ($tenant === null) {
            return;
        }
        Context::add(['tenant_id' => $tenant->id, 'follow_up_id' => $this->followUpId]);

        $tenants->runAs($tenant, function () use ($sender, $locks): void {
            $held = $locks->acquire('follow_up:'.$this->followUpId, $this->followUpId, $this->timeout + 30);
            if ($held === null) {
                return;
            }
            try {
                $followUp = FollowUp::query()->find($this->followUpId);
                if ($followUp !== null) {
                    $sender->send($followUp);
                }
            } finally {
                $held->release();
            }
        });
    }
}
