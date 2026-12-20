<?php

namespace App\Domain\Ai\Team\Models;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Meta de um agente de atendimento, definida numa reunião. Quem confere é o sistema, com os índices
 * do período: o modelo não decide se a meta foi batida (D-148).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $meeting_id
 * @property string $agent_id
 * @property string $set_by_agent_id
 * @property string $metric
 * @property float $target
 * @property float|null $baseline
 * @property string|null $reason
 * @property string $status
 * @property float|null $result
 * @property int|null $sample
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property Carbon|null $evaluated_at
 * @property-read Agent $agent
 */
class TeamGoal extends DomainModel
{
    use BelongsToTenant;

    public const OPEN = 'aberta';

    public const MET = 'atingida';

    public const MISSED = 'nao_atingida';

    public const NO_DATA = 'sem_dados';

    public const REPLACED = 'substituida';

    /**
     * Índices que podem virar meta: rótulo, unidade, se maior é melhor, limites aceitos e amostra mínima para cobrar.
     *
     * @var array<string, array{label: string, unit: string, up: bool, min: float, max: float, sample: int}>
     */
    public const METRICS = [
        'nota_media' => ['label' => 'Nota de qualidade', 'unit' => '', 'up' => true, 'min' => 1.0, 'max' => 10.0, 'sample' => 5],
        'graves_pct' => ['label' => 'Erros graves', 'unit' => '%', 'up' => false, 'min' => 0.0, 'max' => 100.0, 'sample' => 5],
        'conversao_pct' => ['label' => 'Conversão', 'unit' => '%', 'up' => true, 'min' => 1.0, 'max' => 100.0, 'sample' => 5],
        'abandono_pct' => ['label' => 'Abandono', 'unit' => '%', 'up' => false, 'min' => 0.0, 'max' => 100.0, 'sample' => 5],
        'csat_pct' => ['label' => 'Satisfação (CSAT)', 'unit' => '%', 'up' => true, 'min' => 1.0, 'max' => 100.0, 'sample' => 3],
        'fcr_pct' => ['label' => 'Resolvido no 1º contato (FCR)', 'unit' => '%', 'up' => true, 'min' => 1.0, 'max' => 100.0, 'sample' => 3],
        'tme_s' => ['label' => 'Tempo de espera (TME)', 'unit' => ' s', 'up' => false, 'min' => 3.0, 'max' => 600.0, 'sample' => 5],
    ];

    protected $fillable = ['tenant_id', 'meeting_id', 'agent_id', 'set_by_agent_id', 'metric', 'target', 'baseline', 'reason', 'status', 'result', 'sample',
        'starts_at', 'ends_at', 'evaluated_at'];

    protected $attributes = ['status' => self::OPEN, 'result' => null, 'sample' => null, 'evaluated_at' => null, 'baseline' => null];

    protected function casts(): array
    {
        return ['target' => 'float', 'baseline' => 'float', 'result' => 'float', 'sample' => 'integer', 'starts_at' => 'datetime', 'ends_at' => 'datetime', 'evaluated_at' => 'datetime'];
    }

    /** Ex.: "Nota de qualidade ≥ 8,5". */
    public function label(): string
    {
        return self::METRICS[$this->metric]['label'].(self::METRICS[$this->metric]['up'] ? ' ≥ ' : ' ≤ ').self::format($this->metric, $this->target);
    }

    public static function format(string $metric, ?float $value): string
    {
        return $value === null ? 'sem dados' : rtrim(rtrim(number_format($value, 1, ',', '.'), '0'), ',').self::METRICS[$metric]['unit'];
    }

    /** @return BelongsTo<Agent, $this> */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }
}
