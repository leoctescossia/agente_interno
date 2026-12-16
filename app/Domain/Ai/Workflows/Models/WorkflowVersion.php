<?php

namespace App\Domain\Ai\Workflows\Models;

use App\Domain\Ai\Workflows\Graph;
use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Versão publicada (imutável) de um fluxo.
 *
 * @property string $id
 * @property string $workflow_id
 * @property int $version
 * @property array<string, mixed> $graph
 * @property string|null $notes
 * @property string $published_by
 * @property Carbon $created_at
 * @property-read Workflow $workflow
 */
class WorkflowVersion extends DomainModel
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'workflow_id', 'version', 'graph', 'notes', 'published_by'];

    protected function casts(): array
    {
        return ['graph' => 'array', 'version' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Versões de fluxo são imutáveis.'));
    }

    /** @return BelongsTo<Workflow, $this> */
    public function workflow(): BelongsTo
    {
        return $this->belongsTo(Workflow::class);
    }

    public function toGraph(): Graph
    {
        return Graph::fromArray($this->graph);
    }

    public function label(): string
    {
        return $this->workflow->name.' v'.$this->version;
    }
}
