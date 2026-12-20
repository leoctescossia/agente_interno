<?php

namespace App\Domain\Ai\Team\Models;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Team\TeamMetrics;
use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Reunião de uma equipe (D-148): um supervisor e os agentes dele, com o gerente quando ele conduz.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $supervisor_id
 * @property string|null $manager_id
 * @property string $lead_agent_id
 * @property string $kind
 * @property string $status
 * @property Carbon $scheduled_for
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon $period_start
 * @property Carbon $period_end
 * @property list<string> $participants
 * @property string|null $request
 * @property string|null $requested_by
 * @property array<string, mixed>|null $metrics
 * @property string|null $minutes
 * @property string|null $model_label
 * @property int $cost_micros
 * @property int $latency_ms
 * @property string|null $error
 * @property-read Agent $supervisor
 * @property-read Agent $lead
 */
class TeamMeeting extends DomainModel
{
    use BelongsToTenant;

    /** Começo do dia: prioridades, metas e impedimentos (Daily). */
    public const DAILY = 'diaria';

    /** Resumo do turno e correção de rota. */
    public const CHECKPOINT = 'checkpoint';

    /** Fim do dia: resumo da noite e o dia inteiro, com o gerente. */
    public const DAY_REVIEW = 'fechamento';

    /** Revisão, retrospectiva e planejamento da semana, com o gerente. */
    public const WEEKLY = 'semanal';

    /** Pedida por uma pessoa no painel. */
    public const AD_HOC = 'avulsa';

    public const RUNNING = 'em_andamento';

    public const DONE = 'concluida';

    public const IDLE = 'sem_atividade';

    /** O sistema estava desligado na hora, e passou do limite de atraso. */
    public const MISSED = 'perdida';

    public const FAILED = 'falhou';

    protected $fillable = ['tenant_id', 'supervisor_id', 'manager_id', 'lead_agent_id', 'kind', 'status', 'scheduled_for', 'started_at', 'finished_at',
        'period_start', 'period_end', 'participants', 'request', 'requested_by', 'metrics', 'minutes', 'model_label', 'cost_micros', 'latency_ms', 'error'];

    protected function casts(): array
    {
        return ['scheduled_for' => 'datetime', 'started_at' => 'datetime', 'finished_at' => 'datetime', 'period_start' => 'datetime', 'period_end' => 'datetime',
            'participants' => 'array', 'metrics' => 'array', 'cost_micros' => 'integer', 'latency_ms' => 'integer'];
    }

    /**
     * Reuniões que estão acontecendo na tela: preparando, ou com falas que ainda estão aparecendo.
     *
     * @param  Builder<TeamMeeting>  $query
     */
    public function scopeHappening(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q->where('status', self::RUNNING)
            ->orWhere(fn (Builder $q) => $q->where('status', self::DONE)->where('finished_at', '>', TeamMetrics::sql(now()))));
    }

    public function isHappening(): bool
    {
        return $this->status === self::RUNNING || ($this->status === self::DONE && $this->finished_at !== null && $this->finished_at->isFuture());
    }

    /** @return BelongsTo<Agent, $this> */
    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'supervisor_id');
    }

    /** @return BelongsTo<Agent, $this> */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'lead_agent_id');
    }

    /** @return HasMany<TeamMeetingEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(TeamMeetingEntry::class, 'meeting_id')->orderBy('seq');
    }

    /** @return HasMany<TeamGoal, $this> */
    public function goals(): HasMany
    {
        return $this->hasMany(TeamGoal::class, 'meeting_id');
    }
}
