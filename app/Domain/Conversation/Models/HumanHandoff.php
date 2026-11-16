<?php

namespace App\Domain\Conversation\Models;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $conversation_id
 * @property string|null $turn_id
 * @property string|null $reason
 * @property string $source
 * @property string|null $agent
 * @property int $start_seq
 * @property Carbon $started_at
 * @property Carbon|null $resumed_at
 */
class HumanHandoff extends DomainModel
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'conversation_id', 'turn_id', 'reason', 'source', 'agent', 'start_seq', 'started_at', 'resumed_at', 'resumed_source', 'resume_reason'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'resumed_at' => 'datetime', 'start_seq' => 'integer'];
    }
}
