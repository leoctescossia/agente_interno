<?php

namespace App\Logging;

use Illuminate\Log\Logger;
use Monolog\Logger as Monolog;

/** `tap` dos canais de log: acrescenta o MaskPiiProcessor (funciona em qualquer driver). */
final class MaskPii
{
    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();
        if ($monolog instanceof Monolog) {
            $monolog->pushProcessor(new MaskPiiProcessor);
        }
    }
}
