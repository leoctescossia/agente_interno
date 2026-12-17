<?php

namespace App\Domain\Ai\Management\Models;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Relatório de um gerente sobre a operação (D-121).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $manager_id
 * @property string $manager_version_id
 * @property string $trigger
 * @property string|null $focus_agent_id
 * @property Carbon $period_start
 * @property Carbon $period_end
 * @property string $status
 * @property string|null $content
 * @property array<string, mixed>|null $stats
 * @property string|null $model_label
 * @property int|null $cost_micros
 * @property int|null $latency_ms
 * @property string|null $error
 * @property Carbon $created_at
 * @property-read Agent $manager
 * @property-read Agent|null $focusAgent
 */
class ManagementReport extends DomainModel
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    public const DAILY = 'diario';

    public const WEEKLY = 'semanal';

    public const REPEAT = 'repeticao';

    public const MANUAL = 'manual';

    protected $fillable = ['tenant_id', 'manager_id', 'manager_version_id', 'trigger', 'focus_agent_id', 'period_start', 'period_end', 'status',
        'content', 'stats', 'model_label', 'cost_micros', 'latency_ms', 'error'];

    protected function casts(): array
    {
        return ['period_start' => 'datetime', 'period_end' => 'datetime', 'stats' => 'array', 'cost_micros' => 'integer', 'latency_ms' => 'integer'];
    }

    /** @return BelongsTo<Agent, $this> */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'manager_id');
    }

    /** @return BelongsTo<Agent, $this> */
    public function focusAgent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'focus_agent_id');
    }

    /** @return HasMany<ManagementProposal, $this> */
    public function proposals(): HasMany
    {
        return $this->hasMany(ManagementProposal::class, 'report_id');
    }
}
