<?php

namespace App\Domain\Ai\Agents\Models;

use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Versão publicada (imutável) de um agente, com a configuração completa.
 *
 * @property string $id
 * @property string $agent_id
 * @property int $version
 * @property string $name
 * @property string $role
 * @property string $instructions
 * @property string $prompt_mode
 * @property string $prompt
 * @property string $provider_model_id
 * @property string|null $fallback_model_id
 * @property string|null $effort
 * @property bool $show_reasoning
 * @property int $max_output_tokens
 * @property list<string> $tools
 * @property array<string, mixed> $settings
 * @property string|null $notes
 * @property string $published_by
 * @property Carbon $created_at
 * @property-read Agent $agent
 * @property-read ProviderModel $model
 * @property-read ProviderModel|null $fallbackModel
 */
class AgentVersion extends DomainModel
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'agent_id', 'version', 'name', 'role', 'instructions', 'prompt_mode', 'prompt', 'provider_model_id',
        'fallback_model_id', 'effort', 'show_reasoning', 'max_output_tokens', 'tools', 'settings', 'notes', 'published_by'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'show_reasoning' => 'boolean',
            'max_output_tokens' => 'integer',
            'tools' => 'array',
            'settings' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Versões de agente são imutáveis.'));
    }

    /** @return BelongsTo<Agent, $this> */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    /** @return BelongsTo<ProviderModel, $this> */
    public function model(): BelongsTo
    {
        return $this->belongsTo(ProviderModel::class, 'provider_model_id');
    }

    /** @return BelongsTo<ProviderModel, $this> */
    public function fallbackModel(): BelongsTo
    {
        return $this->belongsTo(ProviderModel::class, 'fallback_model_id');
    }
}
