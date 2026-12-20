<?php

namespace App\Domain\Ai\Supervision\Models;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Retorno de um supervisor para um agente: bronca, sugestão ou elogio. Os ativos (menos os elogios)
 * entram no contexto do agente nos próximos turnos, até alguém arquivar (D-120).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $agent_id
 * @property string $from_agent_id
 * @property string|null $review_id
 * @property string|null $meeting_id combinado de uma reunião (D-148): vale até a próxima
 * @property string $kind
 * @property string $text
 * @property bool $active
 * @property string|null $archived_by
 * @property string|null $edited_by
 * @property Carbon|null $edited_at
 * @property Carbon $created_at
 * @property-read Agent $agent
 * @property-read Agent $fromAgent
 * @property-read SupervisionReview|null $review
 */
class AgentFeedback extends DomainModel
{
    use BelongsToTenant;

    protected $table = 'agent_feedbacks';

    public const KINDS = ['bronca', 'sugestao', 'elogio'];

    /** Retornos que viram orientação no contexto do agente. */
    public const GUIDING = ['bronca', 'sugestao'];

    /** Quantos retornos ativos entram no contexto, dos mais recentes. */
    public const IN_CONTEXT = 8;

    protected $fillable = ['tenant_id', 'agent_id', 'from_agent_id', 'review_id', 'meeting_id', 'kind', 'text', 'active', 'archived_by', 'edited_by', 'edited_at'];

    protected $attributes = ['active' => true];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'edited_at' => 'datetime'];
    }

    /** @return BelongsTo<Agent, $this> */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    /** @return BelongsTo<Agent, $this> */
    public function fromAgent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'from_agent_id');
    }

    /** @return BelongsTo<SupervisionReview, $this> */
    public function review(): BelongsTo
    {
        return $this->belongsTo(SupervisionReview::class, 'review_id');
    }
}
