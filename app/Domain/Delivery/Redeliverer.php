<?php

namespace App\Domain\Delivery;

use App\Domain\Delivery\Enums\DeliveryStatus;
use App\Domain\Delivery\Models\Delivery;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Reentrega manual (painel) de uma entrega morta ou em espera de retentativa: volta a pendente,
 * zera as tentativas e envia já. O delivery_id não muda (o chamador deduplica por ele).
 */
final class Redeliverer
{
    public const REDELIVERABLE = [DeliveryStatus::Dead, DeliveryStatus::Failed];

    public function redeliver(Delivery $delivery): Delivery
    {
        $delivery = DB::transaction(function () use ($delivery): Delivery {
            $delivery = Delivery::query()->whereKey($delivery->id)->lockForUpdate()->firstOrFail();
            if (! in_array($delivery->status, self::REDELIVERABLE, true)) {
                throw new InvalidArgumentException('Só entregas mortas ou aguardando retentativa podem ser reenviadas.');
            }
            $delivery->update(['status' => DeliveryStatus::Pending, 'attempts' => 0, 'next_attempt_at' => null]);

            return $delivery;
        });

        OutboxWriter::dispatch($delivery);

        return $delivery;
    }
}
