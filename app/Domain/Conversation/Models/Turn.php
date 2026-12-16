<?php

namespace App\Domain\Conversation\Models;

use App\Domain\Conversation\Enums\TurnStatus;
use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Uma execução do pipeline sobre um intervalo contíguo de mensagens de entrada.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $conversation_id
 * @property TurnStatus $status
 * @property int $input_from_seq
 * @property int $input_to_seq
 * @property Carbon $first_message_at
 * @property Carbon $last_message_at
 * @property Carbon $debounce_deadline
 * @property Carbon|null $not_before
 * @property int $supersede_count
 * @property string|null $superseded_by
 * @property int $attempts
 * @property int $failures
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property array<string, mixed>|null $decision
 * @property array<string, mixed>|null $interpretation
 * @property array<string, mixed>|null $parameters_snapshot
 * @property string|null $flow_version_id legado (motor YAML)
 * @property string|null $workflow_version_id
 * @property string|null $error
 * @property int|null $latency_ms
 * @property int $cost_micros
 * @property bool $shadow
 * @property bool $dry_run
 * @property string|null $dry_run_of turno original reexecutado por este dry-run
 * @property string|null $dry_run_by
 * @property Carbon $created_at
 * @property-read Conversation $conversation
 */
class Turn extends DomainModel
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'conversation_id', 'status', 'input_from_seq', 'input_to_seq', 'first_message_at', 'last_message_at',
        'debounce_deadline', 'not_before', 'supersede_count', 'superseded_by', 'attempts', 'failures', 'started_at',
        'finished_at', 'decision', 'interpretation', 'parameters_snapshot', 'flow_version_id', 'workflow_version_id', 'cost_micros', 'error', 'latency_ms', 'shadow', 'dry_run', 'dry_run_of', 'dry_run_by',
    ];

    protected $attributes = ['supersede_count' => 0, 'attempts' => 0, 'failures' => 0, 'shadow' => false, 'dry_run' => false];

    protected function casts(): array
    {
        return [
            'status' => TurnStatus::class,
            'input_from_seq' => 'integer',
            'input_to_seq' => 'integer',
            'supersede_count' => 'integer',
            'attempts' => 'integer',
            'failures' => 'integer',
            'first_message_at' => 'datetime',
            'last_message_at' => 'datetime',
            'debounce_deadline' => 'datetime',
            'not_before' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'parameters_snapshot' => 'array',
            'interpretation' => 'array',
            'decision' => 'array',
            'shadow' => 'boolean',
            'dry_run' => 'boolean',
        ];
    }

    /** Momento a partir do qual o turno pode rodar: prazo do debounce, ou o backoff de falha se for maior. */
    public function readyAt(): Carbon
    {
        if ($this->not_before !== null && $this->not_before->greaterThan($this->debounce_deadline)) {
            return $this->not_before;
        }

        return $this->debounce_deadline;
    }

    /** @return BelongsTo<Conversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /** @return HasMany<Message, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }
}
