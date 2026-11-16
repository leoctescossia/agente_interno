<?php

namespace App\Domain\Memory;

use App\Domain\Conversation\PhoneNormalizer;
use App\Domain\Support\Validators\Cpf;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Valida e normaliza o valor de um campo conforme a definição em dados_schema (tipo, enum, limites, x-validador).
 */
final class FieldValidator
{
    public function __construct(private readonly PhoneNormalizer $phones) {}

    /**
     * @param  array<string, mixed>  $definition
     * @return array{ok: bool, value: mixed, error: string|null}
     */
    public function validate(array $definition, mixed $value): array
    {
        if ($value === null) {
            return self::fail('valor_vazio');
        }

        $value = match ($definition['type']) {
            'string' => is_scalar($value) ? trim((string) $value) : null,
            'integer' => is_numeric($value) && (int) $value == $value ? (int) $value : null,
            'number' => is_numeric($value) ? (float) $value : null,
            'boolean' => is_bool($value) ? $value : null,
            default => null,
        };
        if ($value === null || $value === '') {
            return self::fail('tipo_invalido');
        }

        if (isset($definition['enum']) && ! in_array($value, $definition['enum'], true)) {
            return self::fail('fora_do_enum');
        }
        if (isset($definition['maxLength']) && is_string($value) && mb_strlen($value) > $definition['maxLength']) {
            return self::fail('longo_demais');
        }
        if (isset($definition['minimum']) && is_numeric($value) && $value < $definition['minimum']) {
            return self::fail('abaixo_do_minimo');
        }
        if (isset($definition['maximum']) && is_numeric($value) && $value > $definition['maximum']) {
            return self::fail('acima_do_maximo');
        }

        return match ($definition['x-validador'] ?? null) {
            'cpf' => Cpf::isValid((string) $value) ? self::ok(Cpf::digits((string) $value)) : self::fail('cpf_invalido'),
            'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false ? self::ok(mb_strtolower((string) $value)) : self::fail('email_invalido'),
            'telefone' => $this->phone((string) $value),
            'data' => $this->date((string) $value),
            default => self::ok($value),
        };
    }

    /** @return array{ok: bool, value: mixed, error: string|null} */
    private function phone(string $value): array
    {
        $result = $this->phones->normalize($value);

        return $result['valid'] ? self::ok($result['e164']) : self::fail('telefone_invalido');
    }

    /** @return array{ok: bool, value: mixed, error: string|null} */
    private function date(string $value): array
    {
        try {
            $date = preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $value, $m) === 1
                ? Carbon::createFromDate((int) $m[3], (int) $m[2], (int) $m[1])
                : Carbon::parse($value);

            return self::ok($date->toDateString());
        } catch (Throwable) {
            return self::fail('data_invalida');
        }
    }

    /** @return array{ok: bool, value: mixed, error: string|null} */
    private static function ok(mixed $value): array
    {
        return ['ok' => true, 'value' => $value, 'error' => null];
    }

    /** @return array{ok: bool, value: mixed, error: string|null} */
    private static function fail(string $error): array
    {
        return ['ok' => false, 'value' => null, 'error' => $error];
    }
}
