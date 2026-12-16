<?php

namespace App\Domain\Ai\Chat;

/**
 * Mensagem neutra (independente de provedor).
 *
 * `raw` guarda o conteúdo original da resposta do provedor (blocos de raciocínio, itens com estado
 * cifrado) para ser devolvido intacto na chamada seguinte ao MESMO tipo de provedor, como exigem
 * as APIs com raciocínio entre chamadas de ferramenta.
 */
final readonly class ChatMessage
{
    /**
     * @param  'user'|'assistant'|'tool'  $role
     * @param  list<array{data_uri: string, detail?: 'low'|'high'}>  $images
     * @param  list<ToolCall>  $toolCalls
     * @param  array{provider: string, content: list<mixed>}|null  $raw
     */
    private function __construct(
        public string $role,
        public string $text = '',
        public array $images = [],
        public array $toolCalls = [],
        public ?string $toolCallId = null,
        public bool $isError = false,
        public ?array $raw = null,
    ) {}

    /** @param list<array{data_uri: string, detail?: 'low'|'high'}> $images */
    public static function user(string $text, array $images = []): self
    {
        return new self('user', $text, $images);
    }

    /**
     * @param  list<ToolCall>  $toolCalls
     * @param  array{provider: string, content: list<mixed>}|null  $raw
     */
    public static function assistant(string $text, array $toolCalls = [], ?array $raw = null): self
    {
        return new self('assistant', $text, toolCalls: $toolCalls, raw: $raw);
    }

    public static function toolResult(string $toolCallId, string $content, bool $isError = false): self
    {
        return new self('tool', $content, toolCallId: $toolCallId, isError: $isError);
    }

    /**
     * O `raw` só vale para o provedor que o produziu.
     *
     * @return list<mixed>|null
     */
    public function rawFor(string $provider): ?array
    {
        return $this->raw !== null && $this->raw['provider'] === $provider ? $this->raw['content'] : null;
    }
}
