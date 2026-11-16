<?php

namespace App\Domain\Conversation\Models;

use App\Domain\Conversation\Enums\MessageStatus;
use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $tenant_id
 * @property string $conversation_id
 * @property string|null $turn_id
 * @property string|null $api_client_id
 * @property int|null $seq
 * @property int|null $part
 * @property string $direction
 * @property string $role
 * @property string|null $content
 * @property string|null $external_message_id
 * @property string|null $payload_hash
 * @property Carbon|null $sent_at
 * @property Carbon $received_at
 * @property array<string, mixed>|null $caller_context
 * @property MessageStatus|null $status
 * @property bool $shadow
 * @property Carbon $created_at
 * @property-read Conversation $conversation
 * @property-read Turn|null $turn
 */
class Message extends DomainModel
{
    use BelongsToTenant;

    public const DIRECTION_IN = 'in';

    public const DIRECTION_OUT = 'out';

    protected $fillable = [
        'tenant_id', 'conversation_id', 'turn_id', 'api_client_id', 'seq', 'part', 'direction', 'role', 'content',
        'external_message_id', 'payload_hash', 'sent_at', 'received_at', 'caller_context', 'status', 'shadow',
    ];

    protected function casts(): array
    {
        return [
            'content' => 'encrypted',
            'caller_context' => 'encrypted:array',
            'status' => MessageStatus::class,
            'seq' => 'integer',
            'part' => 'integer',
            'shadow' => 'boolean',
            'sent_at' => 'datetime',
            'received_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Conversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /** @return BelongsTo<Turn, $this> */
    public function turn(): BelongsTo
    {
        return $this->belongsTo(Turn::class);
    }

    /** @return HasMany<MessageAttachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(MessageAttachment::class);
    }
}
