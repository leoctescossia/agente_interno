<?php

namespace App\Domain\Ai\Team\Models;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Support\Carbon;

/**
 * Uma fala ou um registro da reunião, na ordem em que aparece.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $meeting_id
 * @property int $seq
 * @property string $kind
 * @property string|null $agent_id
 * @property string|null $to_agent_id
 * @property string|null $topic
 * @property string $text
 * @property string|null $ref_id
 * @property Carbon $said_at
 */
class TeamMeetingEntry extends DomainModel
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = ['tenant_id', 'meeting_id', 'seq', 'kind', 'agent_id', 'to_agent_id', 'topic', 'text', 'ref_id', 'said_at'];

    protected function casts(): array
    {
        return ['seq' => 'integer', 'said_at' => 'datetime'];
    }
}
