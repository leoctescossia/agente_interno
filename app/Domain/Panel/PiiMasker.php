<?php

namespace App\Domain\Panel;

/**
 * Mascaramento de dados pessoais no painel (§8.7). Revelar exige a permissão `can_reveal_pii`
 * e gera auditoria (AuditLogger::REVEAL_PII).
 */
final class PiiMasker
{
    private const MASK = '•••';

    /**
     * Campo do fluxo é pessoal quando declara x-pii; sem a marca, é tratado como pessoal (D-46).
     *
     * @param  array<string, array<string, mixed>>  $fieldDefinitions
     */
    public static function isPii(array $fieldDefinitions, string $campo): bool
    {
        return (bool) ($fieldDefinitions[$campo]['x-pii'] ?? true);
    }

    /** Mostra só os 2 últimos caracteres de valores longos. */
    public static function value(mixed $value): string
    {
        if ($value === null) {
            return '—';
        }
        $text = is_scalar($value) ? (string) $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE);

        return mb_strlen($text) > 6 ? self::MASK.mb_substr($text, -2) : self::MASK;
    }

    /** Texto livre (mensagens do cliente): mascara CPF, CNPJ, e-mail e telefone. */
    public static function text(string $text): string
    {
        $patterns = [
            '/\b\d{3}\.?\d{3}\.?\d{3}-?\d{2}\b/u',                     // CPF
            '/\b[0-9A-Z]{2}\.?[0-9A-Z]{3}\.?[0-9A-Z]{3}\/?[0-9A-Z]{4}-?\d{2}\b/u', // CNPJ (inclusive alfanumérico)
            '/[\w.+-]+@[\w-]+\.[\w.-]+/u',                             // e-mail
            '/(\+?55\s?)?\(?\d{2}\)?\s?9?\d{4}[-\s]?\d{4}\b/u',        // telefone
        ];

        return (string) preg_replace($patterns, self::MASK, $text);
    }

    /**
     * Mascara os valores de um mapa de campos extraídos ({campo: {valor, ...}}).
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public static function fields(array $fields): array
    {
        foreach ($fields as $campo => $field) {
            if (is_array($field) && array_key_exists('valor', $field) && $field['valor'] !== null) {
                $fields[$campo]['valor'] = self::value($field['valor']);
            }
        }

        return $fields;
    }
}
