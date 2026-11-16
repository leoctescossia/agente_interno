<?php

namespace App\Domain\Llm;

use RuntimeException;

/** Falha ao chamar o modelo. `retryable`: vale tentar de novo (timeout, 429, 5xx, disjuntor aberto). */
final class LlmException extends RuntimeException
{
    /** @param bool $invalidOutput a resposta chegou, mas fora do formato (vale uma chamada de reparo) */
    public function __construct(string $message, public readonly bool $retryable = true, public readonly ?int $httpStatus = null, public readonly bool $invalidOutput = false)
    {
        parent::__construct($message);
    }
}
