<?php

namespace App\Domain\Ai\Providers\Drivers;

use App\Domain\Llm\LlmException;

final class DataUri
{
    /**
     * Divide um data URI em tipo e conteúdo base64.
     *
     * @return array{0: string, 1: string}
     */
    public static function split(string $uri): array
    {
        if (preg_match('#^data:([^;,]+);base64,(.*)$#s', $uri, $m) === 1) {
            return [$m[1], $m[2]];
        }

        throw new LlmException('Imagem em formato inesperado (esperado data URI base64).', retryable: false);
    }
}
