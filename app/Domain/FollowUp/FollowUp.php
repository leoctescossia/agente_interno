<?php

namespace App\Domain\FollowUp;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Support\Carbon;

/**
 * A sequência de contatos com um lead que não fechou. Depois do primeiro contato enviado, o agente de follow-up
 * assume a conversa no lugar do atendente.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $team_webhook_id
 * @property string $conversation_id
 * @property string $agent_id
 * @property string $status
 * @property int $step
 * @property int $sent
 * @property Carbon|null $last_contact_at
 * @property string|null $note
 * @property list<array{em: string, contato: int, situacao: string, texto: string}>|null $history
 * @property Carbon $updated_at
 */
class FollowUp extends DomainModel
{
    use BelongsToTenant;

    public const ACTIVE = 'ativo';

    public const DONE = 'concluido';

    public const STOPPED = 'parado';

    protected $guarded = [];

    protected $attributes = ['status' => self::ACTIVE, 'step' => 0, 'sent' => 0];

    protected function casts(): array
    {
        return ['step' => 'integer', 'sent' => 'integer', 'last_contact_at' => 'datetime', 'history' => 'encrypted:array'];
    }

    public function record(string $situation, string $text): void
    {
        $this->history = [...($this->history ?? []), ['em' => now()->toIso8601String(), 'contato' => $this->step, 'situacao' => $situation, 'texto' => mb_substr($text, 0, 1000)]];
    }
}
