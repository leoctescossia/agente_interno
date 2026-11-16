<?php

namespace App\Domain\Knowledge\Tools;

use App\Domain\Flow\ParameterSnapshot;
use App\Domain\Llm\LlmCallContext;

/** Contexto de execução das ferramentas num turno (conta as chamadas para o limite por turno). */
final class ToolContext
{
    public int $calls = 0;

    public function __construct(
        public readonly ParameterSnapshot $params,
        public readonly ?string $conversationId = null,
        public readonly ?string $turnId = null,
    ) {}

    public function llmContext(): LlmCallContext
    {
        return new LlmCallContext($this->conversationId, $this->turnId);
    }
}
