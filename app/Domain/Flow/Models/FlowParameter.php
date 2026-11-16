<?php

namespace App\Domain\Flow\Models;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;

/**
 * Valor de parâmetro editável (painel). flow_definition_id nulo = vale para o tenant inteiro.
 *
 * @property string|null $flow_definition_id
 * @property string $key
 * @property mixed $value
 */
class FlowParameter extends DomainModel
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'flow_definition_id', 'key', 'value', 'description', 'updated_by'];

    protected function casts(): array
    {
        return ['value' => 'json'];
    }
}
