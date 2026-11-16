<?php

namespace App\Domain\Conversation\Exceptions;

use RuntimeException;

/** Mesmo message_id reenviado com conteúdo diferente. */
final class IdempotencyConflict extends RuntimeException {}
