<?php

namespace App\Jobs;

use App\Domain\Delivery\DeliveryDispatcher;
use App\Domain\Delivery\Models\Delivery;
use App\Domain\Delivery\OutboxWriter;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Context;

/** Envia uma entrega do outbox. Retentativas são agendadas como novos jobs (backoff da entrega, não do job). */
final class DeliverJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 30;

    public int $tries = 3;

    public function __construct(public readonly string $tenantId, public readonly string $deliveryId)
    {
        $this->onQueue((string) config('ane.delivery.queue'));
    }

    public function handle(TenantContext $tenants, DeliveryDispatcher $dispatcher): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if ($tenant === null) {
            return;
        }

        Context::add(['tenant_id' => $tenant->id, 'delivery_id' => $this->deliveryId]);

        $tenants->runAs($tenant, function () use ($dispatcher): void {
            $retryIn = $dispatcher->attempt($this->deliveryId);
            if ($retryIn !== null && ($delivery = Delivery::query()->find($this->deliveryId)) !== null) {
                OutboxWriter::dispatch($delivery, $retryIn);
            }
        });
    }
}
