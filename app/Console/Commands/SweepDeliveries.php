<?php

namespace App\Console\Commands;

use App\Domain\Delivery\Enums\DeliveryStatus;
use App\Domain\Delivery\Models\Delivery;
use App\Domain\Delivery\OutboxWriter;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** Redespacha entregas pendentes ou com retentativa vencida cujo job se perdeu. */
#[Signature('ane:sweep-deliveries {--grace=60 : segundos de tolerância}')]
#[Description('Redespacha entregas do outbox que não andaram')]
final class SweepDeliveries extends Command
{
    public function handle(TenantContext $tenants): int
    {
        $grace = now()->subSeconds((int) $this->option('grace'));

        $count = $tenants->runAsSystem(function () use ($grace): int {
            $deliveries = Delivery::query()
                ->where(fn ($q) => $q
                    ->where(fn ($q) => $q->where('status', DeliveryStatus::Pending)->where('updated_at', '<', $grace))
                    ->orWhere(fn ($q) => $q->where('status', DeliveryStatus::Failed)->where('next_attempt_at', '<', $grace)))
                ->orderBy('delivery_seq')
                ->limit(500)
                ->get();

            foreach ($deliveries as $delivery) {
                OutboxWriter::dispatch($delivery);
            }

            return $deliveries->count();
        });

        if ($count > 0) {
            $this->info("Entregas redespachadas: $count");
        }

        return self::SUCCESS;
    }
}
