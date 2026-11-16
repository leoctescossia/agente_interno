<?php

namespace App\Domain\Delivery\Callback;

/**
 * Assinatura do callback: Ane-Signature: t=<unix>,v1=<hex>[,v1=<hex>]
 * v1 = HMAC-SHA256(segredo, "<t>." + corpo_bruto). Até dois segredos (rotação).
 */
final class CallbackSigner
{
    /**
     * @param  list<string>  $secrets
     */
    public static function header(array $secrets, int $timestamp, string $body): string
    {
        $parts = ['t='.$timestamp];
        foreach (array_slice($secrets, 0, 2) as $secret) {
            $parts[] = 'v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
        }

        return implode(',', $parts);
    }

    /** Verificação do lado do destinatário (usada em testes e como referência para os chamadores). */
    public static function verify(string $header, string $body, string $secret, int $toleranceSeconds = 300, ?int $now = null): bool
    {
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1') {
                $signatures[] = $value;
            }
        }

        if ($timestamp === null || abs(($now ?? time()) - $timestamp) > $toleranceSeconds) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$body, $secret);
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }
}
