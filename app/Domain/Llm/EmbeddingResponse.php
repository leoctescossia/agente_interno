<?php

namespace App\Domain\Llm;

final readonly class EmbeddingResponse
{
    /**
     * @param  list<list<float>>  $vectors  na mesma ordem dos textos
     */
    public function __construct(public array $vectors, public string $model, public int $inputTokens = 0) {}
}
