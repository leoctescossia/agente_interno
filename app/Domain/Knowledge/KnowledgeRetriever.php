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
     * @param  list<string>|null  $tags  só documentos com ALGUMA destas etiquetas (D-130)
     * @return list<array{id: string, texto: string, titulo: string, categoria: string, etiquetas: list<string>, similaridade: float}>
     */
    public function search(string $query, int $k, float $threshold, ?array $categories, LlmCallContext $context, ?array $tags = null): array
    {
        $vector = $this->llm->embed([$query], 'conhecimento.consulta', $context)->vectors[0];

        $literal = KnowledgeIndexer::vectorLiteral($vector);
        $categories = $categories ?? [];
        $categoryFilter = $categories === [] ? '' : ' and d.category in ('.implode(',', array_fill(0, count($categories), '?')).')';
        $tags = $tags ?? [];
        // jsonb_exists_any em vez do operador ?| (o "?" seria lido como parâmetro pelo PDO).
        $tagFilter = $tags === [] ? '' : ' and jsonb_exists_any(d.tags, array['.implode(',', array_fill(0, count($tags), '?')).']::text[])';

        $rows = DB::select(
            'select c.id, c.content, d.title, d.category, d.tags, 1 - (c.embedding <=> ?::vector) as similarity
               from knowledge_chunks c
               join knowledge_document_versions v on v.id = c.document_version_id and v.status = \'approved\'
               join knowledge_documents d on d.id = v.document_id and d.status = \'active\'
              where c.tenant_id = ?'.$categoryFilter.$tagFilter.'
              order by c.embedding <=> ?::vector
              limit ?',
            [$literal, $this->tenants->id(), ...$categories, ...$tags, $literal, $k],
        );

        $results = [];
        foreach ($rows as $row) {
            if ((float) $row->similarity >= $threshold) {
                $results[] = ['id' => 'kb:'.$row->id, 'texto' => $row->content, 'titulo' => $row->title, 'categoria' => $row->category,
                    'etiquetas' => array_values(array_map('strval', (array) json_decode((string) $row->tags, true))), 'similaridade' => round((float) $row->similarity, 4)];
            }
        }

        return $results;
    }
}
