<?php

namespace App\Domain\Knowledge\Models;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Versão de um documento. Só versões `approved` são consultadas pela Ane.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $document_id
 * @property int $version
 * @property string $content
 * @property string $content_sha256
 * @property string $status
 * @property string|null $embedding_model
 * @property int $chunk_count
 * @property string|null $error
 * @property Carbon|null $approved_at
 * @property string|null $source_name arquivo de origem (D-128)
 * @property string|null $source_mime
 * @property string|null $source_disk
 * @property string|null $source_path
 * @property array<string, mixed>|null $source_meta
 * @property-read KnowledgeDocument $document
 */
class KnowledgeDocumentVersion extends DomainModel
{
    use BelongsToTenant;

    /** Arquivo anexado sendo lido (texto do PDF ou leitura por modelo com visão) antes de indexar. */
    public const EXTRACTING = 'extracting';

    public const INDEXING = 'indexing';

    public const INDEXED = 'indexed';

    public const APPROVED = 'approved';

    public const RETIRED = 'retired';

    public const FAILED = 'failed';

    protected $fillable = ['tenant_id', 'document_id', 'version', 'content', 'content_sha256', 'status', 'embedding_model', 'chunk_count',
        'error', 'created_by', 'approved_by', 'indexed_at', 'approved_at', 'retired_at', 'source_name', 'source_mime', 'source_disk', 'source_path', 'source_meta'];

    protected function casts(): array
    {
        return ['version' => 'integer', 'chunk_count' => 'integer', 'indexed_at' => 'datetime', 'approved_at' => 'datetime', 'retired_at' => 'datetime', 'source_meta' => 'array'];
    }

    /** @return BelongsTo<KnowledgeDocument, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(KnowledgeDocument::class, 'document_id');
    }
}
