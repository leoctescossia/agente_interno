<?php

namespace App\Domain\Ai\Agents\Models;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;

/**
 * @property string $agent_id
 * @property string $prompt
 * @property array<string, mixed> $context
 */
class AgentPromptGeneration extends DomainModel
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = ['tenant_id', 'agent_id', 'provider_model_id', 'instructions', 'context', 'prompt', 'llm_call_id', 'created_by'];

    protected function casts(): array
    {
        return ['context' => 'array'];
    }
}
