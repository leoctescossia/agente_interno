<?php

namespace App\Domain\Ai\Providers\Drivers;

use App\Domain\Llm\LlmException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Requisições HTTP aos provedores: tentativas com espera para 429/5xx/conexão ANTES de
 * qualquer byte da resposta (depois disso, tentar de novo duplicaria a geração).
 */
trait HttpStreaming
{
    /**
     * @param  array<string, string>  $headers
     * @param  int|null  $timeoutS  limite total desta chamada (ex.: revisão antes do envio); null = padrão
     */
    protected function client(?string $apiKey, string $baseUrl, array $headers = [], bool $stream = false, ?int $timeoutS = null): PendingRequest
    {
        $total = $timeoutS !== null ? max(1, $timeoutS) : (int) config('ane.ai.timeout_s', 300);
        $request = Http::baseUrl($baseUrl)
            ->acceptJson()
            ->withHeaders($headers)
            ->connectTimeout(min($total, (int) config('ane.ai.connect_timeout_s', 10)))
            ->timeout($total);
        if ($stream) {
            $request = $request->withOptions(['stream' => true, 'read_timeout' => min($total, (int) config('ane.ai.read_timeout_s', 120))]);
        }

        return $apiKey !== null && $apiKey !== '' ? $request->withToken($apiKey) : $request;
    }

    /**
     * @param  callable(): Response  $send
     *
     * @throws LlmException
     */
    protected function sendWithRetry(callable $send, string $provider): Response
    {
        $maxRetries = (int) config('ane.ai.max_retries', 2);
        $attempt = 0;
        while (true) {
            $attempt++;
            try {
                $response = $send();
            } catch (ConnectionException $e) {
                if ($attempt <= $maxRetries) {
                    usleep($this->backoffMs($attempt, null) * 1000);

                    continue;
                }
                throw new LlmException("Falha de conexão com $provider: ".$e->getMessage());
            }

            if ($response->successful()) {
                return $response;
            }

            $status = $response->status();
            $retryable = $status === 429 || $status >= 500;
            if ($retryable && $attempt <= $maxRetries) {
                usleep($this->backoffMs($attempt, $response->header('Retry-After')) * 1000);

                continue;
            }

            throw new LlmException("$provider respondeu $status: ".$this->errorMessage($response), $retryable, $status);
        }
    }

    protected function errorMessage(Response $response): string
    {
        $body = $response->body();
        $json = json_decode($body, true);
        if (is_array($json)) {
            $message = data_get($json, 'error.message') ?? data_get($json, 'message') ?? data_get($json, 'error');
            if (is_string($message)) {
                return mb_substr($message, 0, 500);
            }
        }

        return mb_substr(trim($body), 0, 300) ?: 'sem detalhes';
    }

    private function backoffMs(int $attempt, ?string $retryAfter): int
    {
        if (is_numeric($retryAfter)) {
            return (int) min(20_000, (float) $retryAfter * 1000);
        }

        return (int) min(8_000, 400 * 2 ** ($attempt - 1) + random_int(0, 250));
    }

    /** @return array<string, mixed> */
    protected static function decodeArguments(string $json): array
    {
        if (trim($json) === '') {
            return [];
        }
        $data = json_decode($json, true);

        return is_array($data) ? $data : ['_invalido' => $json];
    }
}
