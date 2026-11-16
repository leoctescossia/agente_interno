<?php

namespace App\Domain\Memory\Models;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;

/**
 * Auditoria do estado: antes, depois, origem e motivo de cada alteração (somente inserção).
 *
 * @property string $conversation_id
 * @property string|null $turn_id
 * @property string $path
 * @property mixed $before
 * @property mixed $after
 * @property bool $accepted
 * @property string $origin
 * @property string $reason
 * @property string|null $actor
 */
class StateEvent extends DomainModel
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = ['tenant_id', 'conversation_id', 'turn_id', 'path', 'before', 'after', 'accepted', 'origin', 'reason', 'actor'];

    protected function casts(): array
    {
        return ['before' => 'encrypted:json', 'after' => 'encrypted:json', 'accepted' => 'boolean'];
    }
}
