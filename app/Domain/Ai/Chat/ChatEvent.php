<?php

namespace App\Domain\Ai\Chat;

/** Pedaço de uma resposta em streaming (texto, raciocínio resumido ou chamada de ferramenta pronta). */
final readonly class ChatEvent
{
    public const TEXT = 'text';

    public const REASONING = 'reasoning';

    public const TOOL_CALL = 'tool_call';

    public function __construct(
        public string $type,
        public string $delta = '',
        public ?ToolCall $toolCall = null,
    ) {}
}
