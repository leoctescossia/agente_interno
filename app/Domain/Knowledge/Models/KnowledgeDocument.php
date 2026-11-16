<?php

namespace App\Domain\Knowledge\Models;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $title
 * @property string $category
 * @property string $status
 */
class KnowledgeDocument extends DomainModel
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'title', 'category', 'status'];

    /** @return HasMany<KnowledgeDocumentVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(KnowledgeDocumentVersion::class, 'document_id');
    }
}
