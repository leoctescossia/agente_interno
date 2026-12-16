<?php

namespace App\Domain\Ai\Chat;

final readonly class ChatResult
{
    public const STOP_END = 'end';

    public const STOP_TOOL_USE = 'tool_use';

    public const STOP_MAX_TOKENS = 'max_tokens';

    public const STOP_REFUSAL = 'refusal';

    /**
     * @param  list<ToolCall>  $toolCalls
     * @param  array{provider: string, content: list<mixed>}|null  $raw  ver ChatMessage::$raw
     */
    public function __construct(
        public string $text,
        public string $reasoning,
        public array $toolCalls,
        public ChatUsage $usage,
        public string $stopReason,
        public string $model,
        public ?string $requestId = null,
        public ?array $raw = null,
        public ?int $costMicros = null,
        public int $latencyMs = 0,
    ) {}

    /** A mensagem do assistente para continuar a conversa (laço de ferramentas). */
    public function asMessage(): ChatMessage
    {
        return ChatMessage::assistant($this->text, $this->toolCalls, $this->raw);
    }

    /** @return array<string, mixed>|null */
    public function json(): ?array
    {
        $text = trim($this->text);
        if (str_starts_with($text, '```')) {
            $text = trim((string) preg_replace('/^```(?:json)?|```$/m', '', $text));
        }
        $data = json_decode($text, true);

        return is_array($data) ? $data : null;
    }

    public function withCost(?int $costMicros, int $latencyMs): self
    {
        return new self($this->text, $this->reasoning, $this->toolCalls, $this->usage, $this->stopReason,
            $this->model, $this->requestId, $this->raw, $costMicros, $latencyMs);
    }
}
