<?php

namespace App\Domain\Ai\Runtime\Models;

use App\Domain\Ai\Workflows\Models\WorkflowVersion;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Uma execução do grafo para um turno.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string|null $workflow_version_id
 * @property string|null $conversation_id
 * @property string|null $turn_id
 * @property string $status
 * @property bool $dry_run
 * @property string|null $etapa
 * @property string|null $final_agent_key
 * @property int $steps
 * @property int $transfers
 * @property int $cost_micros
 * @property int|null $duration_ms
 * @property array<string, mixed>|null $output
 * @property string|null $error
 * @property Carbon $started_at
 * @property Carbon|null $finished_at
 * @property-read WorkflowVersion|null $workflowVersion
 * @property-read Conversation|null $conversation
 */
class Execution extends DomainModel
{
    use BelongsToTenant;

    public const RUNNING = 'running';

    public const OK = 'ok';

    public const NO_REPLY = 'sem_resposta';

    public const FAILED = 'falhou';

    public const DISCARDED = 'descartada';

    protected $fillable = ['tenant_id', 'workflow_version_id', 'conversation_id', 'turn_id', 'status', 'dry_run', 'etapa', 'final_agent_key',
        'steps', 'transfers', 'cost_micros', 'duration_ms', 'output', 'error', 'started_at', 'finished_at'];

    protected function casts(): array
    {
        return [
            'dry_run' => 'boolean',
            'steps' => 'integer',
            'transfers' => 'integer',
            'cost_micros' => 'integer',
            'duration_ms' => 'integer',
            'output' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<WorkflowVersion, $this> */
    public function workflowVersion(): BelongsTo
    {
        return $this->belongsTo(WorkflowVersion::class);
    }

    /** @return BelongsTo<Conversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /** @return HasMany<ExecutionStep, $this> */
    public function stepRecords(): HasMany
    {
        return $this->hasMany(ExecutionStep::class)->orderBy('seq');
    }

    /** @return HasMany<ExecutionEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(ExecutionEvent::class)->orderBy('seq');
    }
}
