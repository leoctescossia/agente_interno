<?php

namespace App\Domain\Delivery\Enums;

enum DeliveryStatus: string
{
    case Pending = 'pending';
    /** Falhou e aguarda nova tentativa em next_attempt_at. */
    case Failed = 'failed';
    case Delivered = 'delivered';
    /** Esgotou as tentativas; reentrega só manual. */
    case Dead = 'dead';
    /** Modo sombra: processado, nunca enviado. */
    case ShadowSuppressed = 'shadow_suppressed';
    /** Cliente de API sem callback_url: resposta disponível só por GET. */
    case Skipped = 'skipped';

    /** Ainda pode ser enviada (bloqueia a ordem das seguintes). */
    public function isOutstanding(): bool
    {
        return $this === self::Pending || $this === self::Failed;
    }
}
