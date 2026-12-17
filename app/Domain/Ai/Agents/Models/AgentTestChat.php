<?php

namespace App\Domain\Ai\Agents\Models;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Conversa de teste com o rascunho de um agente (aba Conversa do painel). Não é conversa de cliente:
 * não passa pelo fluxo nem pela supervisão (D-122).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $agent_id
 * @property int $user_id
 * @property string $title
 * @property list<array<string, mixed>> $messages
 * @property int $cost_micros
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Agent $agent
 */
class AgentTestChat extends DomainModel
{
    use BelongsToTenant;

    /** Mensagens guardadas por conversa (as mais antigas saem). */
    public const MAX_MESSAGES = 80;

    protected $fillable = ['tenant_id', 'agent_id', 'user_id', 'title', 'messages', 'cost_micros'];

    protected function casts(): array
    {
        return ['messages' => 'array'];
    }

    /** @return BelongsTo<Agent, $this> */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    /**
     * Histórico enviado ao modelo: sem as mensagens de erro, das mais recentes (até 40).
     *
     * @return list<array{role: 'user'|'assistant', text: string, attachment?: array<string, mixed>}>
     */
    public function history(): array
    {
        $out = [];
        foreach ($this->messages as $m) {
            if (! ($m['error'] ?? false) && in_array($m['role'] ?? null, ['user', 'assistant'], true)) {
                $entry = ['role' => $m['role'] === 'user' ? 'user' : 'assistant', 'text' => (string) ($m['text'] ?? '')];
                if ($entry['role'] === 'user' && is_array($m['attachment'] ?? null)) {
                    $entry['attachment'] = $m['attachment'];
                }
                $out[] = $entry;
            }
        }

        return array_slice($out, -40);
    }
}
