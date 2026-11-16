<?php

namespace App\Domain\Llm\Contracts;

use App\Domain\Llm\EmbeddingResponse;
use App\Domain\Llm\LlmException;
use App\Domain\Llm\LlmRequest;
use App\Domain\Llm\LlmResponse;

interface LlmProvider
{
    /** @throws LlmException */
    public function generate(LlmRequest $request, string $model): LlmResponse;

    /**
     * @param  list<string>  $texts
     *
     * @throws LlmException
     */
    public function embed(array $texts, string $model, int $dimensions): EmbeddingResponse;
}
