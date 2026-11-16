<?php

namespace App\Domain\Llm\Models;

use App\Domain\Support\DomainModel;

/**
 * Prompt versionado. tenant_id nulo = prompt do núcleo. Não usa o escopo de tenant porque
 * os prompts do núcleo são compartilhados; as consultas filtram explicitamente.
 *
 * @property string $id
 * @property string|null $tenant_id
 * @property string $key
 * @property int $version
 * @property string $content
 * @property string $sha256
 * @property bool $active
 */
class PromptVersion extends DomainModel
{
    protected $fillable = ['tenant_id', 'key', 'version', 'content', 'sha256', 'active', 'source'];

    protected function casts(): array
    {
        return ['version' => 'integer', 'active' => 'boolean'];
    }
}
