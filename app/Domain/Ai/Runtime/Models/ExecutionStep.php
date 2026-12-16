<?php

namespace App\Domain\Ai\Runtime\Models;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Support\Carbon;

/**
 * Um passo da execução (um nó, uma consulta, uma reescrita).
 *
 * @property string $id
 * @property string $execution_id
 * @property int $seq
 * @property string $node_id
 * @property string $node_type
 * @property string $kind
 * @property string|null $agent_id
 * @property string|null $agent_version_id
 * @property string|null $provider_model_id
 * @property string $status
 * @property array<string, mixed>|null $input
 * @property array<string, mixed>|null $output
 * @property string|null $reasoning
 * @property list<array<string, mixed>>|null $tool_calls
 * @property int $input_tokens
 * @property int $output_tokens
 * @property int $cost_micros
 * @property int $latency_ms
 * @property string|null $error
 * @property Carbon $started_at
 * @property Carbon|null $finished_at
 */
class ExecutionStep extends DomainModel
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    public const CREATED_AT = null;

    protected $fillable = ['tenant_id', 'execution_id', 'seq', 'node_id', 'node_type', 'kind', 'agent_id', 'agent_version_id', 'provider_model_id',
        'status', 'input', 'output', 'reasoning', 'tool_calls', 'input_tokens', 'output_tokens', 'cost_micros', 'latency_ms', 'error', 'started_at', 'finished_at'];

    protected function casts(): array
    {
        return [
            'seq' => 'integer',
            'input' => 'array',
            'output' => 'array',
            'tool_calls' => 'array',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'cost_micros' => 'integer',
            'latency_ms' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
