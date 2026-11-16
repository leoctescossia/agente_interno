<?php

namespace App\Domain\Knowledge\Tools;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;

/**
 * @property string $tool
 * @property array<string, mixed> $input
 * @property array<string, mixed>|null $output
 * @property bool $cache_hit
 * @property string $status
 */
class ToolCall extends DomainModel
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = ['tenant_id', 'conversation_id', 'turn_id', 'tool', 'input', 'output', 'cache_hit', 'status', 'error', 'latency_ms'];

    protected function casts(): array
    {
        return ['input' => 'array', 'output' => 'array', 'cache_hit' => 'boolean'];
    }
}
