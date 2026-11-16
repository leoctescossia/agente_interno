<?php

namespace App\Domain\Conversation\Turn;

final readonly class OutboundMessage
{
    public function __construct(public string $text, public int $delayMs = 0) {}
}
