<?php

namespace App\Domain\Knowledge;

use App\Domain\Knowledge\Models\KnowledgeDocumentVersion;
use App\Domain\Llm\LlmCallContext;
use App\Domain\Llm\LlmGateway;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Gera os trechos e embeddings de uma versão (status indexing → indexed). Reindexar substitui os trechos. */
final class KnowledgeIndexer
{
    public function __construct(private readonly Chunker $chunker, private readonly LlmGateway $llm) {}

    public function index(KnowledgeDocumentVersion $version): void
    {
        $version->loadMissing('document');
        $chunks = $this->chunker->split($version->document->title, $version->content);

        $vectors = [];
        $model = (string) config('ane.llm.embeddings.model');
        foreach (array_chunk($chunks, max(1, (int) config('ane.llm.embeddings.batch_size'))) as $batch) {
            $response = $this->llm->embed(array_column($batch, 'content'), 'conhecimento.indexacao', new LlmCallContext);
            $vectors = [...$vectors, ...$response->vectors];
            $model = $response->model;
        }

        DB::transaction(function () use ($version, $chunks, $vectors, $model): void {
            DB::table('knowledge_chunks')->where('document_version_id', $version->id)->delete();
            foreach ($chunks as $i => $chunk) {
                DB::insert(
                    'insert into knowledge_chunks (id, tenant_id, document_version_id, ordinal, content, metadata, embedding, created_at) values (?, ?, ?, ?, ?, ?::jsonb, ?::vector, ?)',
                    [(string) Str::uuid7(), $version->tenant_id, $version->id, $i + 1, $chunk['content'],
                        (string) json_encode(['titulo' => $version->document->title, 'secao' => $chunk['heading']], JSON_UNESCAPED_UNICODE),
                        self::vectorLiteral($vectors[$i]), now()],
                );
            }
            $version->update([
                'status' => $version->status === KnowledgeDocumentVersion::APPROVED ? KnowledgeDocumentVersion::APPROVED : KnowledgeDocumentVersion::INDEXED,
                'chunk_count' => count($chunks), 'embedding_model' => $model, 'indexed_at' => now(), 'error' => null,
            ]);
        });
    }

    /** @param list<float> $vector */
    public static function vectorLiteral(array $vector): string
    {
        return '['.implode(',', array_map(fn (float $v) => sprintf('%.7F', $v), $vector)).']';
    }
}
