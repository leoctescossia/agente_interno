<?php

namespace App\Domain\Conversation\Turn;

/** Mensagem ao cliente: texto ou, com `$image` (chave em FlowImages), imagem enviada pelo fluxo. */
final readonly class OutboundMessage
{
    public function __construct(public string $text, public int $delayMs = 0, public ?string $image = null) {}
}
