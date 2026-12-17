<?php

namespace App\Domain\Ai\Assistant\Models;

use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Conversa com o assistente do painel (D-125), de uma pessoa.
 *
 * @property string $id
 * @property string $tenant_id
 * @property int $user_id
 * @property string $title
 * @property string|null $provider_model_id
 * @property string $status
 * @property string|null $error
 * @property int $cost_micros
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read ProviderModel|null $model
 */
class AssistantThread extends DomainModel
{
    use BelongsToTenant;

    public const IDLE = 'livre';

    public const WORKING = 'trabalhando';

    public const FAILED = 'falhou';

    protected $fillable = ['tenant_id', 'user_id', 'title', 'provider_model_id', 'status', 'error', 'cost_micros'];

    protected $attributes = ['status' => self::IDLE, 'cost_micros' => 0];

    /** @return BelongsTo<ProviderModel, $this> */
    public function model(): BelongsTo
    {
        return $this->belongsTo(ProviderModel::class, 'provider_model_id');
    }

    /** @return HasMany<AssistantMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(AssistantMessage::class, 'thread_id');
    }
}
