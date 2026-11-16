<?php

namespace App\Domain\Delivery\Models;

use App\Domain\Conversation\Models\Conversation;
use App\Domain\Delivery\Enums\DeliveryStatus;
use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use App\Domain\Tenancy\Models\ApiClient;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Linha do outbox: criada na mesma transação do turno, enviada depois por callback.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $conversation_id
 * @property string|null $turn_id
 * @property string|null $api_client_id
 * @property int $delivery_seq
 * @property string $event
 * @property array<string, mixed> $payload
 * @property DeliveryStatus $status
 * @property int $attempts
 * @property Carbon|null $next_attempt_at
 * @property Carbon|null $delivered_at
 * @property int|null $last_http_status
 * @property string|null $last_error
 * @property Carbon $created_at
 * @property-read Conversation $conversation
 * @property-read ApiClient|null $apiClient
 */
class Delivery extends DomainModel
{
    use BelongsToTenant;

    public const EVENT_RESPONSE_READY = 'response.ready';

    public const EVENT_STATUS_CHANGED = 'conversation.status_changed';

    protected $fillable = [
        'tenant_id', 'conversation_id', 'turn_id', 'api_client_id', 'delivery_seq', 'event', 'payload', 'status',
        'attempts', 'next_attempt_at', 'delivered_at', 'last_http_status', 'last_error',
    ];

    protected $attributes = ['attempts' => 0];

    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array',
            'status' => DeliveryStatus::class,
            'delivery_seq' => 'integer',
            'attempts' => 'integer',
            'next_attempt_at' => 'datetime',
            'delivered_at' => 'datetime',
            'last_http_status' => 'integer',
        ];
    }

    /** @return BelongsTo<Conversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /** @return BelongsTo<ApiClient, $this> */
    public function apiClient(): BelongsTo
    {
        return $this->belongsTo(ApiClient::class);
    }

    /** @return HasMany<DeliveryAttempt, $this> */
    public function attemptsLog(): HasMany
    {
        return $this->hasMany(DeliveryAttempt::class);
    }
}
