<?php

namespace App\Domain\Ai\Team\Models;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Support\Carbon;

/**
 * Pergunta de satisfação (CSAT, 1 a 5) feita no fim de um atendimento (D-146).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $conversation_id
 * @property string|null $agent_id
 * @property string $asked_turn_id
 * @property string|null $answer_turn_id
 * @property int|null $score
 * @property Carbon $asked_at
 * @property Carbon|null $answered_at
 */
class SatisfactionSurvey extends DomainModel
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'conversation_id', 'agent_id', 'asked_turn_id', 'answer_turn_id', 'score', 'asked_at', 'answered_at'];

    protected $attributes = ['score' => null, 'answer_turn_id' => null, 'answered_at' => null];

    protected function casts(): array
    {
        return ['score' => 'integer', 'asked_at' => 'datetime', 'answered_at' => 'datetime'];
    }
}
