<?php

namespace App\Domain\Knowledge\Models;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Pasta da base de conhecimento (D-130), com subpastas. Só organiza o painel.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string|null $parent_id
 * @property string $name
 */
class KnowledgeFolder extends DomainModel
{
    use BelongsToTenant;

    public const MAX_DEPTH = 5;

    protected $fillable = ['tenant_id', 'parent_id', 'name'];

    /** @return HasMany<KnowledgeDocument, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(KnowledgeDocument::class, 'folder_id');
    }

    /** @return HasMany<KnowledgeFolder, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /**
     * Ids desta pasta e dos seus ancestrais (para impedir ciclos ao mover).
     *
     * @return list<string>
     */
    public function lineage(): array
    {
        $ids = [];
        $current = $this;
        while ($current !== null && count($ids) <= self::MAX_DEPTH + 1) {
            $ids[] = $current->id;
            $current = $current->parent_id !== null ? self::query()->find($current->parent_id) : null;
        }

        return $ids;
    }
}
