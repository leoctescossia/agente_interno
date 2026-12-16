<?php

namespace App\Domain\Ai\Runtime\Models;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Support\Carbon;

/**
 * Evento da linha do tempo de uma execução (o mesmo que vai ao vivo pelo Reverb, sem os deltas).
 *
 * @property string $execution_id
 * @property int $seq
 * @property string $type
 * @property array<string, mixed> $payload
 * @property Carbon $created_at
 */
class ExecutionEvent extends DomainModel
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = ['tenant_id', 'execution_id', 'seq', 'type', 'payload'];

    protected function casts(): array
    {
        return ['seq' => 'integer', 'payload' => 'array'];
    }
}
