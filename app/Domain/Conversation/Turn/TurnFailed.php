<?php

namespace App\Domain\Conversation\Turn;

use RuntimeException;

/** Falha recuperável do turno (ex.: modelo indisponível). O fluxo não avança; o turno é reagendado. */
final class TurnFailed extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason = 'falha_turno')
    {
        parent::__construct($message);
    }
}
