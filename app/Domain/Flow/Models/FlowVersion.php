<?php

namespace App\Domain\Flow\Models;

use App\Domain\Flow\CompiledFlow;
use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $tenant_id
 * @property string $flow_definition_id
 * @property int $number
 * @property int $schema_version
 * @property string $source_yaml
 * @property array<string, mixed> $compiled
 * @property string $checksum
 * @property string $status
 * @property Carbon|null $published_at
 * @property string|null $published_by
 * @property-read FlowDefinition $definition
 */
class FlowVersion extends DomainModel
{
    use BelongsToTenant;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_ARCHIVED = 'archived';

    protected $fillable = ['tenant_id', 'flow_definition_id', 'number', 'schema_version', 'source_yaml', 'compiled', 'checksum', 'status', 'published_at', 'published_by'];

    protected function casts(): array
    {
        return ['compiled' => 'array', 'number' => 'integer', 'schema_version' => 'integer', 'published_at' => 'datetime'];
    }

    /** @return BelongsTo<FlowDefinition, $this> */
    public function definition(): BelongsTo
    {
        return $this->belongsTo(FlowDefinition::class, 'flow_definition_id');
    }

    public function flow(): CompiledFlow
    {
        return new CompiledFlow($this->compiled);
    }

    /** Identificador legível: <fluxo>@<número>. */
    public function label(): string
    {
        return $this->flow()->name().'@'.$this->number;
    }
}
