<?php

namespace App\Domain\Media\Fetch;

use RuntimeException;

/** Falha transitória (ou não) ao baixar o anexo. */
final class FetchFailed extends RuntimeException
{
    public function __construct(string $message, public readonly bool $retryable = true)
    {
        parent::__construct($message);
    }
}
