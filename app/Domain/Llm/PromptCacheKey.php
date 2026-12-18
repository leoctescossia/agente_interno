<?php

namespace App\Domain\Llm;

/**
 * A OpenAI aceita `prompt_cache_key` com no máximo 64 caracteres (acima disso responde 400 e a
 * chamada falha inteira, como na leitura de mídia). Chaves maiores viram prefixo legível + hash,
 * estáveis para o mesmo texto (o cache continua funcionando).
 */
final class PromptCacheKey
{
    public const MAX = 64;

    public static function fit(string $key): string
    {
        if (strlen($key) <= self::MAX) {
            return $key;
        }

        return substr($key, 0, self::MAX - 33).':'.substr(hash('sha256', $key), 0, 32);
    }
}
