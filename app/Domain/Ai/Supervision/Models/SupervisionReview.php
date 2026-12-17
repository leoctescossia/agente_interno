<?php

namespace App\Domain\Ai\Supervision\Models;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Runtime\Models\Execution;
use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Revisão de um turno por um agente de supervisão (D-120).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $supervisor_id
 * @property string $supervisor_version_id
 * @property string|null $conversation_id
 * @property string|null $turn_id
 * @property string|null $execution_id
 * @property string|null $test_chat_id conversa de teste revisada (modo local, D-127)
 * @property string|null $test_agent_id
 * @property string|null $test_message_id
 * @property string $status
 * @property string|null $verdict
 * @property int|null $score
 * @property string|null $summary
 * @property list<string>|null $correction
 * @property string $correction_status
 * @property string|null $model_label
 * @property int|null $cost_micros
 * @property int|null $latency_ms
 * @property string|null $error
 * @property Carbon $created_at
 * @property-read Agent $supervisor
 * @property-read Execution|null $execution
 */
class SupervisionReview extends DomainModel
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    public const OK = 'ok';

    public const FAILED = 'falhou';

    public const VERDICTS = ['ok', 'ajustar', 'grave'];

    public const CORRECTION_NONE = 'nenhuma';

    public const CORRECTION_SENT = 'enviada';

    /** O supervisor sugeriu a correção, mas ele não tem permissão para falar com o cliente. */
    public const CORRECTION_DISABLED = 'desligada';

    /** A conversa já seguiu (novo turno) quando a revisão terminou: a correção não foi enviada. */
    public const CORRECTION_LATE = 'atrasada';

    protected $fillable = ['tenant_id', 'supervisor_id', 'supervisor_version_id', 'conversation_id', 'turn_id', 'execution_id', 'test_chat_id', 'test_agent_id', 'test_message_id', 'status', 'verdict',
        'score', 'summary', 'correction', 'correction_status', 'model_label', 'cost_micros', 'latency_ms', 'error'];

    protected function casts(): array
    {
        return ['correction' => 'array', 'score' => 'integer', 'cost_micros' => 'integer', 'latency_ms' => 'integer'];
    }

    /** @return BelongsTo<Agent, $this> */
    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'supervisor_id');
    }

    /** @return BelongsTo<Execution, $this> */
    public function execution(): BelongsTo
    {
        return $this->belongsTo(Execution::class);
    }

    /** @return HasMany<AgentFeedback, $this> */
    public function feedbacks(): HasMany
    {
        return $this->hasMany(AgentFeedback::class, 'review_id');
    }
}
