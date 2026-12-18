<?php

namespace App\Domain\Knowledge\Models;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * @property string $id
 * @property string $title
 * @property string $category
 * @property string $status
 * @property string|null $folder_id pasta (D-130)
 * @property list<string> $tags etiquetas (D-130)
 */
class KnowledgeDocument extends DomainModel
{
    use BelongsToTenant;

    public const MAX_TAGS = 20;

    protected $fillable = ['tenant_id', 'title', 'category', 'status', 'folder_id', 'tags'];

    protected $attributes = ['tags' => '[]'];

    protected function casts(): array
    {
        return ['tags' => 'array'];
    }

    /**
     * Etiquetas limpas: minúsculas, sem espaços sobrando, sem repetição, até 40 caracteres e MAX_TAGS.
     *
     * @param  list<string>|string|null  $tags  lista ou texto separado por vírgulas
     * @return list<string>
     */
    public static function normalizeTags(array|string|null $tags): array
    {
        $list = is_string($tags) ? explode(',', $tags) : ($tags ?? []);
        $out = [];
        foreach ($list as $tag) {
            $tag = mb_substr(trim((string) preg_replace('/\s+/u', ' ', mb_strtolower((string) $tag))), 0, 40);
            if ($tag !== '' && ! in_array($tag, $out, true)) {
                $out[] = $tag;
            }
        }

        return array_slice($out, 0, self::MAX_TAGS);
    }

    /**
     * Etiquetas em uso no tenant, das mais usadas para as menos.
     *
     * @return list<string>
     */
    public static function tagsInUse(int $limit = 200): array
    {
        $rows = self::query()->toBase()->selectRaw('t.tag, count(*) as n')
            ->crossJoin(DB::raw('jsonb_array_elements_text(knowledge_documents.tags) as t(tag)'))
            ->groupBy('t.tag')->orderByDesc('n')->orderBy('t.tag')->limit($limit)->get();

        return array_values(array_map(fn ($r) => (string) $r->tag, $rows->all()));
    }

    /** @return HasMany<KnowledgeDocumentVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(KnowledgeDocumentVersion::class, 'document_id');
    }
}
