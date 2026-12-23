<?php

namespace App\Domain\Ai\Chat;

/** De onde vem a chamada (para o registro em llm_calls e o custo por conversa/turno). */
final readonly class ChatCallContext
{
    public function __construct(
        public string $purpose,
        public string $slot = 'agente',
        public ?string $conversationId = null,
        public ?string $turnId = null,
        public ?string $mediaAnalysisId = null,
        /** @var list<string> */
        public array $promptVersionIds = [],
    ) {}
}
