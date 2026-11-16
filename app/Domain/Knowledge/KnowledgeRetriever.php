<?php

namespace App\Domain\Knowledge;

use App\Domain\Llm\LlmCallContext;
use App\Domain\Llm\LlmGateway;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Busca top-k por similaridade de cosseno (pgvector), SEMPRE filtrada pelo tenant atual e por
 * versões aprovadas. Abaixo do limiar, não há base: o chamador não pode responder com conteúdo.
 */
final class KnowledgeRetriever
{
    public function __construct(private readonly LlmGateway $llm, private readonly TenantContext $tenants) {}

    /**
     * @param  list<string>|null  $categories
     * @return list<array{id: string, texto: string, titulo: string, categoria: string, similaridade: float}>
     */
    public function search(string $query, int $k, float $threshold, ?array $categories, LlmCallContext $context): array
    {
        $vector = $this->llm->embed([$query], 'conhecimento.consulta', $context)->vectors[0];

        $literal = KnowledgeIndexer::vectorLiteral($vector);
        $categories = $categories ?? [];
        $categoryFilter = $categories === [] ? '' : ' and d.category in ('.implode(',', array_fill(0, count($categories), '?')).')';

        $rows = DB::select(
            'select c.id, c.content, d.title, d.category, 1 - (c.embedding <=> ?::vector) as similarity
               from knowledge_chunks c
               join knowledge_document_versions v on v.id = c.document_version_id and v.status = \'approved\'
               join knowledge_documents d on d.id = v.document_id and d.status = \'active\'
              where c.tenant_id = ?'.$categoryFilter.'
              order by c.embedding <=> ?::vector
              limit ?',
            [$literal, $this->tenants->id(), ...$categories, $literal, $k],
        );

        $results = [];
        foreach ($rows as $row) {
            if ((float) $row->similarity >= $threshold) {
                $results[] = ['id' => 'kb:'.$row->id, 'texto' => $row->content, 'titulo' => $row->title, 'categoria' => $row->category, 'similaridade' => round((float) $row->similarity, 4)];
            }
        }

        return $results;
    }
}
