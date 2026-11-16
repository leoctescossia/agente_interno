<?php

namespace App\Domain\Conversation\Models;

use App\Domain\Conversation\Enums\ConversationStatus;
use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use App\Domain\Tenancy\Models\ApiClient;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $tenant_id
 * @property string|null $api_client_id
 * @property string $conversation_key
 * @property ConversationStatus $status
 * @property string|null $flow_version_id
 * @property int $last_seq
 * @property int $last_delivery_seq
 * @property Carbon|null $last_inbound_at
 * @property Carbon|null $last_outbound_at
 * @property int $cost_total_micros
 * @property bool $shadow
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read ApiClient|null $apiClient
 */
class Conversation extends DomainModel
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'api_client_id', 'conversation_key', 'status', 'shadow', 'flow_version_id'];

    protected $attributes = ['status' => 'em_andamento', 'last_seq' => 0, 'last_delivery_seq' => 0, 'cost_total_micros' => 0, 'shadow' => false];

    protected function casts(): array
    {
        return [
            'status' => ConversationStatus::class,
            'last_seq' => 'integer',
            'last_delivery_seq' => 'integer',
            'cost_total_micros' => 'integer',
            'shadow' => 'boolean',
            'last_inbound_at' => 'datetime',
            'last_outbound_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ApiClient, $this> */
    public function apiClient(): BelongsTo
    {
        return $this->belongsTo(ApiClient::class);
    }

    /** @return HasMany<Message, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /** @return HasMany<Turn, $this> */
    public function turns(): HasMany
    {
        return $this->hasMany(Turn::class);
    }

    /** Recarrega a linha com SELECT … FOR UPDATE (deve estar dentro de uma transação). */
    public function lockForUpdateFresh(): self
    {
        /** @var self */
        return self::query()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();
    }
}
