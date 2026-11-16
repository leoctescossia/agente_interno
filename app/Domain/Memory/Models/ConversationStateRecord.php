<?php

namespace App\Domain\Memory\Models;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;

/**
 * @property string $id
 * @property string $conversation_id
 * @property string|null $flow_version_id
 * @property string|null $etapa
 * @property array<string, mixed> $core
 * @property array<string, array<string, mixed>> $dados
 * @property int $version
 */
class ConversationStateRecord extends DomainModel
{
    use BelongsToTenant;

    protected $table = 'conversation_state';

    protected $fillable = ['tenant_id', 'conversation_id', 'flow_version_id', 'etapa', 'core', 'dados', 'version'];

    protected function casts(): array
    {
        return ['core' => 'encrypted:array', 'dados' => 'encrypted:array', 'version' => 'integer'];
    }
}
