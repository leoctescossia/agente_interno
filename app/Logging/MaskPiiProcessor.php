<?php

namespace App\Logging;

use App\Domain\Panel\PiiMasker;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Mascara CPF, CNPJ, e-mail e telefone em toda linha de log (mensagem, contexto e extra), §13.
 * Chaves de identificação (`id`, `*_id`) ficam intactas para não quebrar a correlação.
 */
final class MaskPiiProcessor implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: PiiMasker::text($record->message),
            context: self::mask($record->context),
            extra: self::mask($record->extra),
        );
    }

    /**
     * @param  array<mixed>  $values
     * @return array<mixed>
     */
    private static function mask(array $values, int $depth = 0): array
    {
        if ($depth > 6) {
            return $values;
        }
        foreach ($values as $key => $value) {
            if (is_string($key) && ($key === 'id' || str_ends_with($key, '_id'))) {
                continue;
            }
            if (is_string($value)) {
                $values[$key] = PiiMasker::text($value);
            } elseif (is_array($value)) {
                $values[$key] = self::mask($value, $depth + 1);
            }
        }

        return $values;
    }
}
