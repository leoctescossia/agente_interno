<?php

namespace App\Domain\Conversation\Models;

use App\Domain\Conversation\Enums\ConversationStatus;
use App\Domain\Delivery\Models\Delivery;
use App\Domain\Knowledge\Tools\ToolCall;
use App\Domain\Llm\Models\LlmCall;
use App\Domain\Media\Models\MediaAnalysis;
use App\Domain\Memory\Models\ConversationStateRecord;
use App\Domain\Memory\Models\StateEvent;
use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use App\Domain\Tenancy\Models\ApiClient;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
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
 * @property string|null $wa_phone_number_id
 * @property string|null $wa_contact
 * @property bool $ai_enabled
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read ApiClient|null $apiClient
 * @property-read ConversationStateRecord|null $stateRecord
 */
class Conversation extends DomainModel
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'api_client_id', 'conversation_key', 'status', 'shadow', 'flow_version_id'];

    protected $attributes = ['status' => 'em_andamento', 'last_seq' => 0, 'last_delivery_seq' => 0, 'cost_total_micros' => 0, 'shadow' => false, 'ai_enabled' => true];

    protected function casts(): array
    {
        return [
            'status' => ConversationStatus::class,
            'last_seq' => 'integer',
            'last_delivery_seq' => 'integer',
            'cost_total_micros' => 'integer',
            'shadow' => 'boolean',
            'ai_enabled' => 'boolean',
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

    /** @return HasOne<ConversationStateRecord, $this> */
    public function stateRecord(): HasOne
    {
        return $this->hasOne(ConversationStateRecord::class);
    }

    /** @return HasMany<StateEvent, $this> */
    public function stateEvents(): HasMany
    {
        return $this->hasMany(StateEvent::class);
    }

    /** @return HasMany<MediaAnalysis, $this> */
    public function mediaAnalyses(): HasMany
    {
        return $this->hasMany(MediaAnalysis::class);
    }

    /** @return HasMany<MessageAttachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(MessageAttachment::class);
    }

    /** @return HasMany<LlmCall, $this> */
    public function llmCalls(): HasMany
    {
        return $this->hasMany(LlmCall::class);
    }

    /** @return HasMany<ToolCall, $this> */
    public function toolCalls(): HasMany
    {
        return $this->hasMany(ToolCall::class);
    }

    /** @return HasMany<Delivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class);
    }

    /** Recarrega a linha com SELECT … FOR UPDATE (deve estar dentro de uma transação). */
    public function lockForUpdateFresh(): self
    {
        /** @var self */
        return self::query()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();
    }
}
