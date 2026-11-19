<?php

namespace App\Domain\Flow\Models;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Valor de parâmetro editável (painel). flow_definition_id nulo = vale para o tenant inteiro.
 *
 * @property string|null $flow_definition_id
 * @property string $key
 * @property mixed $value
 * @property string|null $description
 * @property string|null $updated_by
 * @property-read FlowDefinition|null $flowDefinition
 */
class FlowParameter extends DomainModel
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'flow_definition_id', 'key', 'value', 'description', 'updated_by'];

    protected function casts(): array
    {
        return ['value' => 'json'];
    }

    /** @return BelongsTo<FlowDefinition, $this> */
    public function flowDefinition(): BelongsTo
    {
        return $this->belongsTo(FlowDefinition::class);
    }
}
