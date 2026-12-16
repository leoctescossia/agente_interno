<?php

namespace App\Domain\Ai\Providers\Contracts;

use App\Domain\Ai\Chat\ChatEvent;
use App\Domain\Ai\Chat\ChatRequest;
use App\Domain\Ai\Chat\ChatResult;
use App\Domain\Ai\Providers\Capabilities;
use App\Domain\Ai\Providers\ModelInfo;
use App\Domain\Ai\Providers\Models\ProviderConnection;
use App\Domain\Llm\LlmException;
use Closure;

/** Implementação de um tipo de provedor. Sem estado: a conexão chega em cada chamada. */
interface ChatDriver
{
    /**
     * Chamada com streaming. `$onEvent` recebe os pedaços enquanto chegam (painel ao vivo).
     *
     * @param  (Closure(ChatEvent): void)|null  $onEvent
     *
     * @throws LlmException
     */
    public function chat(ProviderConnection $connection, string $model, ChatRequest $request, Capabilities $caps, ?Closure $onEvent = null): ChatResult;

    /**
     * @return list<ModelInfo>
     *
     * @throws LlmException
     */
    public function models(ProviderConnection $connection): array;
}
