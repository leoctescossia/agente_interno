<?php

namespace App\Domain\Flow\Models;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Texto de mensagem versionado. `exato` é enviado sem reformulação; `adaptavel` pode ser reescrito pelo LLM (Fase 4).
 *
 * @property string $id
 * @property string|null $flow_definition_id
 * @property string $key
 * @property string $mode
 * @property string $body
 * @property list<string> $variables
 * @property list<string> $required_snippets
 * @property int $version
 * @property bool $active
 * @property string|null $updated_by
 * @property-read FlowDefinition|null $flowDefinition
 */
class MessageTemplate extends DomainModel
{
    use BelongsToTenant;

    public const MODE_EXACT = 'exato';

    public const MODE_ADAPTIVE = 'adaptavel';

    protected $fillable = ['tenant_id', 'flow_definition_id', 'key', 'mode', 'body', 'variables', 'required_snippets', 'version', 'active', 'updated_by'];

    protected function casts(): array
    {
        return ['variables' => 'array', 'required_snippets' => 'array', 'version' => 'integer', 'active' => 'boolean'];
    }

    /** @return BelongsTo<FlowDefinition, $this> */
    public function flowDefinition(): BelongsTo
    {
        return $this->belongsTo(FlowDefinition::class);
    }
}
