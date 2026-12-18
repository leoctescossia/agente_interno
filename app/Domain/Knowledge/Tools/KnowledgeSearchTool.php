<?php

namespace App\Domain\Knowledge\Tools;

use App\Domain\Knowledge\KnowledgeBase;
use App\Domain\Knowledge\KnowledgeRetriever;
use App\Domain\Knowledge\Models\KnowledgeDocument;
use App\Domain\Knowledge\Models\KnowledgeDocumentVersion;

/** busca_conhecimento: trechos aprovados mais próximos da consulta (top-k acima do limiar). */
final class KnowledgeSearchTool implements Tool
{
    public const NAME = 'busca_conhecimento';

    public function __construct(private readonly KnowledgeRetriever $retriever, private readonly KnowledgeBase $knowledge) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Busca na base de conhecimento aprovada do tenant os trechos mais relevantes para uma pergunta.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'additionalProperties' => false, 'required' => ['consulta'], 'properties' => [
            'consulta' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 1000],
            'categorias' => ['type' => ['array', 'null'], 'items' => ['type' => 'string']],
            'etiquetas' => ['type' => ['array', 'null'], 'items' => ['type' => 'string']],
        ]];
    }

    public function cacheRevision(): string
    {
        return $this->knowledge->revision();
    }

    public function handle(array $input, ToolContext $context): array
    {
        // Base vazia: não gasta embedding da consulta.
        if (! KnowledgeDocumentVersion::query()->where('status', KnowledgeDocumentVersion::APPROVED)->exists()) {
            return ['trechos' => []];
        }

        $categories = isset($input['categorias']) && is_array($input['categorias']) ? array_values(array_filter($input['categorias'], 'is_string')) : null;
        $tags = isset($input['etiquetas']) && is_array($input['etiquetas']) ? KnowledgeDocument::normalizeTags(array_values(array_filter($input['etiquetas'], 'is_string'))) : null;

        return ['trechos' => $this->retriever->search(
            (string) $input['consulta'],
            (int) $context->params->get('conhecimento.k'),
            (float) $context->params->get('conhecimento.limiar_similaridade'),
            $categories,
            $context->llmContext(),
            $tags !== [] ? $tags : null,
        )];
    }
}
