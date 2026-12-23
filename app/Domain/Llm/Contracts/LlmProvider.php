<?php

namespace App\Domain\Llm\Contracts;

use App\Domain\Ai\Providers\Models\ProviderConnection;
use App\Domain\Llm\EmbeddingResponse;
use App\Domain\Llm\LlmException;
use App\Domain\Llm\LlmRequest;
use App\Domain\Llm\LlmResponse;
use App\Domain\Llm\TranscriptionResponse;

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

    /**
     * @param  ProviderConnection|null  $connection  conexão escolhida no painel (D-165); null = credenciais padrão
     *
     * @throws LlmException
     */
    public function transcribe(string $audio, string $filename, string $model, ?ProviderConnection $connection = null): TranscriptionResponse;
}
