<?php

namespace App\Domain\Ai\Supervision\Models;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Ajuste do supervisor no prompt de um atendente (D-138).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $agent_id
 * @property string $supervisor_id
 * @property string|null $review_id
 * @property string|null $feedback_id
 * @property string|null $repeated_feedback_id
 * @property string $status
 * @property string|null $reason
 * @property string $before_text
 * @property string $after_text
 * @property string|null $from_version_id
 * @property string|null $to_version_id
 * @property string|null $reverted_by
 * @property Carbon|null $reverted_at
 * @property string|null $edited_by
 * @property Carbon|null $edited_at
 * @property Carbon $created_at
 * @property-read Agent $agent
 * @property-read Agent $supervisor
 * @property-read SupervisionReview|null $review
 */
class PromptEdit extends DomainModel
{
    use BelongsToTenant;

    protected $table = 'supervision_prompt_edits';

    public const APPLIED = 'aplicado';

    public const REFUSED = 'recusado';

    public const REVERTED = 'desfeito';

    protected $fillable = ['tenant_id', 'agent_id', 'supervisor_id', 'review_id', 'feedback_id', 'repeated_feedback_id', 'status', 'reason',
        'before_text', 'after_text', 'from_version_id', 'to_version_id', 'reverted_by', 'reverted_at', 'edited_by', 'edited_at'];

    protected function casts(): array
    {
        return ['reverted_at' => 'datetime', 'edited_at' => 'datetime'];
    }

    /** @return BelongsTo<Agent, $this> */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    /** @return BelongsTo<Agent, $this> */
    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'supervisor_id');
    }

    /** @return BelongsTo<SupervisionReview, $this> */
    public function review(): BelongsTo
    {
        return $this->belongsTo(SupervisionReview::class, 'review_id');
    }
}
