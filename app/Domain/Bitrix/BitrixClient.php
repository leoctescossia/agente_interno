<?php

namespace App\Domain\Bitrix;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Chamadas REST ao Bitrix24 pelo webhook do .env. */
final class BitrixClient
{
    /** Bloqueios temporários de volume (apidocs.bitrix24.com/limits.html). */
    private const BUSY = ['QUERY_LIMIT_EXCEEDED', 'OPERATION_TIME_LIMIT', 'INTERNAL_SERVER_ERROR'];

    private function __construct(private readonly string $url) {}

    /** @throws BitrixException */
    public static function make(): self
    {
        return new self(BitrixWebhook::url() ?? throw new BitrixException('Webhook do Bitrix24 ausente ou inválido no .env (ANE_BITRIX_WEBHOOK_URL).', false));
    }

    /**
     * @param  array<string, mixed>  $params
     *
     * @throws BitrixException
     */
    public function call(string $method, array $params = [], int $timeout = 25): mixed
    {
        try {
            $response = Http::timeout($timeout)->connectTimeout(10)->withoutRedirecting()->acceptJson()->asJson()->post($this->url.$method, $params);
        } catch (ConnectionException) {
            // A mensagem original traz o endereço com o segredo: não repassar.
            throw new BitrixException("$method: sem resposta do Bitrix24.", true);
        }

        $body = $response->json();
        $code = is_array($body) && is_scalar($body['error'] ?? null) ? (string) $body['error'] : null;
        if ($code !== null || ! $response->successful()) {
            $detail = is_array($body) && is_string($body['error_description'] ?? null) ? strip_tags($body['error_description']) : '';
            throw new BitrixException(
                mb_substr("$method: ".trim(($code ?? 'HTTP '.$response->status()).' '.$detail), 0, 400),
                in_array($code, self::BUSY, true) || $response->status() === 429 || $response->serverError(),
            );
        }
        if (! is_array($body) || ! array_key_exists('result', $body)) {
            throw new BitrixException("$method: resposta inesperada do Bitrix24.", true);
        }

        return $body['result'];
    }
}
