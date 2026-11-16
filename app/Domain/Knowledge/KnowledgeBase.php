<?php

namespace App\Domain\Knowledge;

use App\Domain\Knowledge\Models\KnowledgeDocument;
use App\Domain\Knowledge\Models\KnowledgeDocumentVersion;
use App\Jobs\IndexKnowledgeVersionJob;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Ciclo de vida dos documentos: cadastrar versão (indexa) → aprovar (passa a ser consultada,
 * aposentando a aprovada anterior do mesmo documento) → aposentar.
 */
final class KnowledgeBase
{
    public function addVersion(string $title, string $category, string $content, ?string $actor = null, ?KnowledgeDocument $document = null): KnowledgeDocumentVersion
    {
        $content = trim($content);
        if ($content === '' || mb_strlen($content) > (int) config('ane.knowledge.max_document_chars')) {
            throw new InvalidArgumentException('Conteúdo vazio ou grande demais.');
        }
        if (preg_match('/^[a-z0-9_]+(:[a-z0-9_]+)?$/', $category) !== 1) {
            throw new InvalidArgumentException('Categoria inválida (ex.: faq, playbook:objecoes).');
        }

        $version = DB::transaction(function () use ($title, $category, $content, $actor, $document): KnowledgeDocumentVersion {
            $document ??= KnowledgeDocument::create(['title' => $title, 'category' => $category]);
            $document = KnowledgeDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();
            $document->update(['title' => $title, 'category' => $category]);

            $sha = hash('sha256', $content);
            $latest = KnowledgeDocumentVersion::query()->where('document_id', $document->id)->orderByDesc('version')->first();
            if ($latest !== null && $latest->content_sha256 === $sha && $latest->status !== KnowledgeDocumentVersion::FAILED) {
                return $latest; // mesmo conteúdo: nada a fazer
            }

            return KnowledgeDocumentVersion::create([
                'document_id' => $document->id,
                'version' => ($latest->version ?? 0) + 1,
                'content' => $content,
                'content_sha256' => $sha,
                'status' => KnowledgeDocumentVersion::INDEXING,
                'created_by' => $actor,
            ]);
        });

        if ($version->status === KnowledgeDocumentVersion::INDEXING) {
            DB::afterCommit(fn () => IndexKnowledgeVersionJob::dispatch($version->tenant_id, $version->id));
        }

        return $version;
    }

    public function approve(KnowledgeDocumentVersion $version, ?string $actor = null): KnowledgeDocumentVersion
    {
        if ($version->status !== KnowledgeDocumentVersion::INDEXED) {
            throw new InvalidArgumentException("Só versões indexadas podem ser aprovadas (status atual: {$version->status}).");
        }

        return DB::transaction(function () use ($version, $actor): KnowledgeDocumentVersion {
            KnowledgeDocumentVersion::query()->where('document_id', $version->document_id)
                ->where('status', KnowledgeDocumentVersion::APPROVED)->whereKeyNot($version->id)
                ->update(['status' => KnowledgeDocumentVersion::RETIRED, 'retired_at' => now()]);
            $version->update(['status' => KnowledgeDocumentVersion::APPROVED, 'approved_by' => $actor, 'approved_at' => now()]);
            KnowledgeDocument::query()->whereKey($version->document_id)->update(['status' => 'active']);

            return $version;
        });
    }

    public function retire(KnowledgeDocumentVersion $version): void
    {
        $version->update(['status' => KnowledgeDocumentVersion::RETIRED, 'retired_at' => now()]);
    }

    /** Muda sempre que o conjunto consultável muda (aprovação/aposentadoria): invalida o cache de ferramentas. */
    public function revision(): string
    {
        $row = KnowledgeDocumentVersion::query()->where('status', KnowledgeDocumentVersion::APPROVED)
            ->selectRaw('count(*) as n, max(approved_at) as last, string_agg(id::text, \',\' order by id) as ids')->first();

        return hash('xxh128', ($row?->getAttribute('n') ?? 0).'|'.($row?->getAttribute('last') ?? '').'|'.($row?->getAttribute('ids') ?? ''));
    }
}
