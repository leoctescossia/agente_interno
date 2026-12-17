<?php

namespace App\Domain\Ai\Workflows\Models;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Fluxo em grafo. `graph` é o rascunho; execuções usam a versão publicada do fluxo ativo.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string $description
 * @property array<string, mixed> $graph
 * @property bool $active
 * @property string|null $published_version_id
 * @property string|null $managed_by_agent_id
 * @property Carbon|null $archived_at
 * @property Carbon $updated_at
 * @property-read WorkflowVersion|null $publishedVersion
 */
class Workflow extends DomainModel
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'name', 'description', 'graph', 'managed_by_agent_id'];

    protected $attributes = ['description' => ''];

    protected function casts(): array
    {
        return ['graph' => 'array', 'active' => 'boolean', 'archived_at' => 'datetime'];
    }

    /** @return BelongsTo<WorkflowVersion, $this> */
    public function publishedVersion(): BelongsTo
    {
        return $this->belongsTo(WorkflowVersion::class, 'published_version_id');
    }
}
