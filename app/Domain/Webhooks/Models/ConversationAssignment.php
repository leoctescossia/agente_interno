<?php

namespace App\Domain\Webhooks\Models;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Support\Carbon;

/**
 * O atendente que a distribuição deu a uma conversa (um por conversa, para sempre).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $team_webhook_id
 * @property string $conversation_id
 * @property string $agent_id
 * @property Carbon $assigned_at
 */
class ConversationAssignment extends DomainModel
{
    use BelongsToTenant;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['assigned_at' => 'datetime'];
    }
}
