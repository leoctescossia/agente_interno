<?php

namespace App\Domain\Ai\Chat;

use Closure;

/**
 * Pedido a um modelo. Parâmetros que o modelo não suporta são removidos pelo gateway
 * (pelas capacidades cadastradas), nunca enviados às cegas.
 */
final readonly class ChatRequest
{
    public const EFFORTS = ['low', 'medium', 'high', 'xhigh', 'max'];

    /**
     * @param  list<ChatMessage>  $messages
     * @param  list<ChatTool>  $tools
     * @param  array<string, mixed>|null  $outputSchema  JSON Schema estrito da resposta final
     * @param  'low'|'medium'|'high'|'xhigh'|'max'|null  $effort
     */
    public function __construct(
        public string $system,
        public array $messages,
        public array $tools = [],
        public ?array $outputSchema = null,
        public string $schemaName = 'saida',
        public ?string $effort = null,
        public bool $showReasoning = true,
        public int $maxOutputTokens = 4096,
        public ?string $cacheKey = null,
        /** Tempo máximo da chamada, quando o provedor o controla (Claude Code); null = padrão do provedor. */
        public ?int $timeoutS = null,
        /** Diz se a pessoa pediu para parar: o Claude Code é encerrado no meio da chamada. */
        public ?Closure $shouldStop = null,
    ) {}

    /** @param list<ChatMessage> $messages */
    public function withMessages(array $messages): self
    {
        return new self($this->system, $messages, $this->tools, $this->outputSchema, $this->schemaName,
            $this->effort, $this->showReasoning, $this->maxOutputTokens, $this->cacheKey, $this->timeoutS, $this->shouldStop);
    }

    /** @param array<string, mixed> $changes */
    public function with(array $changes): self
    {
        $values = get_object_vars($this);

        return new self(...array_replace($values, array_intersect_key($changes, $values)));
    }
}
