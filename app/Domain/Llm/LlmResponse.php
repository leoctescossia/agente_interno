<?php

namespace App\Domain\Llm;

final readonly class LlmResponse
{
    /**
     * @param  array<string, mixed>|null  $json  saída estruturada já decodificada (quando havia schema)
     */
    public function __construct(
        public string $text,
        public ?array $json,
        public string $model,
        public int $inputTokens = 0,
        public int $cachedTokens = 0,
        public int $outputTokens = 0,
        public int $reasoningTokens = 0,
        public ?string $providerRequestId = null,
    ) {}
}
