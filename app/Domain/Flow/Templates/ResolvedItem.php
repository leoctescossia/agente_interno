<?php

namespace App\Domain\Flow\Templates;

/** Item do plano já resolvido para texto-base (antes da eventual reescrita pelo LLM). */
final class ResolvedItem
{
    /** Consulta para a base de conhecimento (itens de resposta a dúvida). */
    public ?string $knowledgeQuery = null;

    /** @var list<array{id: string, texto: string}> trechos recuperados que podem apoiar a resposta */
    public array $knowledge = [];

    /** @var list<string> ids dos trechos que o texto final cita */
    public array $sources = [];

    /**
     * @param  list<string>  $requiredSnippets  trechos que precisam sobreviver à reescrita (já renderizados)
     */
    public function __construct(
        public readonly string $id,
        public readonly string $planType,
        public readonly string $templateKey,
        public readonly int $templateVersion,
        public readonly string $baseText,
        public readonly string $mode,
        public readonly array $requiredSnippets,
        public readonly ?string $questionText,
        public string $text,
        public string $origin = 'template',
    ) {}

    public function adaptive(): bool
    {
        return $this->mode === 'adaptavel' || $this->knowledge !== [];
    }
}
