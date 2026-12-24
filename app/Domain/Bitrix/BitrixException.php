<?php

namespace App\Domain\Bitrix;

use RuntimeException;

/** Falha numa chamada ao Bitrix24. A mensagem nunca leva o endereço do webhook (é um segredo). */
final class BitrixException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $retryable)
    {
        parent::__construct($message);
    }
}
