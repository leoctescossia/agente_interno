<?php

namespace App\Domain\Flow\Exceptions;

use RuntimeException;

final class FlowCompilationFailed extends RuntimeException
{
    /** @param list<string> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct("Fluxo inválido:\n- ".implode("\n- ", $errors));
    }
}
