<?php

namespace App\Domain\Llm;

/** A quem atribuir a chamada (custos e auditoria). */
final readonly class LlmCallContext
{
    public function __construct(
        public ?string $conversationId = null,
        public ?string $turnId = null,
        public ?string $mediaAnalysisId = null,
    ) {}
}
