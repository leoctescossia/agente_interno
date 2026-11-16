<?php

namespace App\Domain\Llm;

/**
 * Pedido ao modelo, independente de provedor. As mensagens vêm em camadas, da mais estável
 * (núcleo) para a mais variável (entrada), para aproveitar o cache de prompt (§9 do prompt).
 */
final readonly class LlmRequest
{
    /**
     * @param  list<array{role: 'system'|'user'|'assistant', text: string}>  $messages
     * @param  list<array{data_uri: string, detail: 'low'|'high'}>  $images  anexadas à última mensagem de usuário
     * @param  array<string, mixed>|null  $schema  JSON Schema estrito da saída
     * @param  list<string>  $promptVersionIds
     */
    public function __construct(
        public string $slot,
        public string $purpose,
        public array $messages,
        public ?array $schema = null,
        public ?string $schemaName = null,
        public array $images = [],
        public ?string $cacheKey = null,
        public ?int $maxOutputTokens = null,
        public array $promptVersionIds = [],
    ) {}

    /** @param 'system'|'user'|'assistant' $role */
    public function withExtraMessage(string $role, string $text): self
    {
        return new self($this->slot, $this->purpose, [...$this->messages, ['role' => $role, 'text' => $text]], $this->schema,
            $this->schemaName, $this->images, $this->cacheKey, $this->maxOutputTokens, $this->promptVersionIds);
    }
}
