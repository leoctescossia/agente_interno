<?php

namespace App\Domain\Flow\Engine;

/**
 * O que precisa ser comunicado (o motor não escreve texto; o Responder resolve cada item).
 */
final readonly class PlanItem
{
    public const TEMPLATE = 'template';

    public const KNOWLEDGE_ANSWER = 'resposta_conhecimento';

    public const CLARIFICATION = 'esclarecimento';

    public const REPEAT_QUESTION = 'reapresentar_pergunta';

    public const RESUME_STEP = 'retomar_etapa';

    /**
     * @param  array<string, mixed>  $variables  valores já avaliados
     */
    public function __construct(
        public string $type,
        public ?string $template = null,
        public array $variables = [],
        public string $mode = 'exato',
        public bool $pendingQuestion = false,
        public bool $optional = false,
        public ?string $query = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'tipo' => $this->type,
            'template' => $this->template,
            'variaveis' => $this->variables,
            'modo' => $this->mode,
            'pergunta_pendente' => $this->pendingQuestion,
            'opcional' => $this->optional,
            'consulta' => $this->query,
        ], fn ($v) => $v !== null && $v !== [] && $v !== false);
    }
}
