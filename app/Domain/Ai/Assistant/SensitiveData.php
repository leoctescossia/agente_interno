<?php

namespace App\Domain\Ai\Assistant;

/**
 * Máscara do que o assistente lê dos clientes (D-167): CPF, CNPJ, RG, CNH, telefone e e-mail deixam de ir
 * para o modelo; sobram só os 2 últimos dígitos, para distinguir um do outro. Nome e endereço ficam.
 * Na dúvida, mascara: qualquer sequência de 9 dígitos ou mais também vai.
 */
final class SensitiveData
{
    /** Campos extraídos ou guardados que são mascarados mesmo quando o valor não tem formato reconhecível. */
    private const FIELD = '/cpf|cnpj|cnh|(^|_)rg($|_)|telefone|celular|whatsapp|fone|e?mail|numero_documento|documento_numero|_documento$|registro/i';

    private const PATTERNS = [
        '/[\w.+-]+@[\w-]+\.[\w.-]+/u',
        '/(?<!\d)[0-9A-Z]{2}\.?[0-9A-Z]{3}\.?[0-9A-Z]{3}\/[0-9A-Z]{4}-?\d{2}(?!\d)/u',     // CNPJ
        '/(?<!\d)\d{3}[ .]?\d{3}[ .]?\d{3}[ .\/-]{0,2}\d{2}(?!\d)/u',                       // CPF
        '/(?<!\d)\d{1,2}\.\d{3}\.\d{3}-?[\dXx](?![\dA-Za-z])/u',                            // RG
        '/(?<!\d)(?:\+?55[ -]?)?\(?\d{2}\)?[ -]?9?\d{4}[ -]?\d{4}(?!\d)/u',                 // telefone
        '/(?<!\d)9\d{4}-\d{4}(?!\d)/u',                                                     // celular sem DDD
        '/(?<=\bRG|\bCNH)\D{0,12}\d{5,}[\dXx-]*/iu',
        '/\d{9,}/u',
    ];

    public static function text(string $text): string
    {
        foreach (self::PATTERNS as $pattern) {
            $text = (string) preg_replace_callback($pattern, fn (array $m) => self::hide($m[0]), $text);
        }

        return $text;
    }

    public static function field(string $name, mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return $value;
        }
        if (preg_match(self::FIELD, $name) === 1) {
            return self::hide(is_scalar($value) ? (string) $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE));
        }

        return self::deep($value);
    }

    /** Mascara todo texto de uma estrutura, inclusive os campos com nome sensível. */
    public static function deep(mixed $value): mixed
    {
        if (is_string($value)) {
            return self::text($value);
        }
        if (! is_array($value)) {
            // Número longo guardado como número (ex.: CPF em JSON).
            return is_int($value) && $value >= 100_000_000 ? self::hide((string) $value) : $value;
        }
        $out = [];
        foreach ($value as $key => $item) {
            $out[$key] = is_string($key) ? self::field($key, $item) : self::deep($item);
        }

        return $out;
    }

    private static function hide(string $value): string
    {
        $digits = preg_replace('/\D+/', '', $value) ?? '';

        return '•••'.(strlen($digits) >= 6 ? substr($digits, -2) : '');
    }
}
