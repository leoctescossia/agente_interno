<?php

namespace App\Domain\Ai\Assistant\Models;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Mensagem de uma conversa com o assistente: da pessoa, do assistente (com chamadas de ferramenta),
 * resultado de ferramenta, ou evento (ex.: a pessoa confirmou uma publicação).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $thread_id
 * @property string $role
 * @property string|null $text
 * @property list<array{id: string, name: string, arguments: array<string, mixed>}>|null $tool_calls
 * @property string|null $tool_call_id
 * @property string|null $tool_name
 * @property bool $is_error
 * @property array<string, mixed>|null $action
 * @property int|null $cost_micros
 * @property int|null $latency_ms
 * @property Carbon $created_at
 * @property-read AssistantThread $thread
 */
class AssistantMessage extends DomainModel
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = ['tenant_id', 'thread_id', 'role', 'text', 'tool_calls', 'tool_call_id', 'tool_name', 'is_error', 'action', 'cost_micros', 'latency_ms'];

    protected $attributes = ['is_error' => false];

    protected function casts(): array
    {
        return ['tool_calls' => 'array', 'action' => 'array', 'is_error' => 'boolean'];
    }

    /** @return BelongsTo<AssistantThread, $this> */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(AssistantThread::class, 'thread_id');
    }
}
