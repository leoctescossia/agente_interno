<?php

namespace App\Domain\Flow\Exceptions;

use RuntimeException;

/** Fluxo publicado inconsistente em tempo de execução (não deveria passar da compilação). */
final class FlowRuntimeError extends RuntimeException {}
