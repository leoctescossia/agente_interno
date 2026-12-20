<?php

namespace App\Domain\Ai\Team\Models;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Management\Models\ManagementProposal;
use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Aviso para a pessoa responsável, mostrado em todo o painel até ela decidir a correção, dispensar ou a situação passar (D-151, D-152).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $agent_id
 * @property string $kind
 * @property string $text
 * @property string|null $review_id
 * @property list<string>|null $review_ids revisões com delírio
 * @property string|null $analysis_status
 * @property array{diagnostico?: string, causa?: string, casos?: array<string, array{disse: string, correto: string}>, versao?: int, supervisor?: string, descartadas?: list<array{titulo: string, motivo: string}>, erro?: string}|null $analysis
 * @property Carbon|null $analysis_at
 * @property string|null $model_label
 * @property int|null $cost_micros
 * @property Carbon|null $closed_at
 * @property string|null $closed_by
 * @property Carbon $created_at
 * @property-read Agent $agent
 */
class AgentAlert extends DomainModel
{
    use BelongsToTenant;

    public const DELIRIUM = 'delirio';

    public const ANALYZING = 'analisando';

    public const ANALYSIS_MINUTES = 15;

    public const READY = 'pronta';

    public const FAILED = 'falhou';

    protected $fillable = ['tenant_id', 'agent_id', 'kind', 'text', 'review_id', 'review_ids', 'analysis_status', 'analysis', 'analysis_at', 'model_label', 'cost_micros', 'closed_at', 'closed_by'];

    protected function casts(): array
    {
        return ['closed_at' => 'datetime', 'review_ids' => 'array', 'analysis' => 'array', 'analysis_at' => 'datetime', 'cost_micros' => 'integer'];
    }

    /** @return BelongsTo<Agent, $this> */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    /** Análise em andamento; passado o prazo, ela se perdeu (ex.: PC desligado) e pode ser pedida de novo. */
    public function analyzing(): bool
    {
        return $this->analysis_status === self::ANALYZING && $this->analysis_at?->isAfter(now()->subMinutes(self::ANALYSIS_MINUTES)) === true;
    }

    /** Situação para o painel: uma análise que se perdeu aparece como falha, para a pessoa pedir outra. */
    public function shownStatus(): ?string
    {
        return $this->analysis_status === self::ANALYZING && ! $this->analyzing() ? self::FAILED : $this->analysis_status;
    }

    /** @return HasMany<ManagementProposal, $this> */
    public function proposals(): HasMany
    {
        return $this->hasMany(ManagementProposal::class, 'alert_id');
    }
}
