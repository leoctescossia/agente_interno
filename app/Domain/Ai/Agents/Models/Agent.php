<?php

namespace App\Domain\Ai\Agents\Models;

use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Agente de IA. Esta linha é o rascunho editável; execuções usam a versão publicada.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $key
 * @property string $name
 * @property string $role
 * @property string $avatar_shape
 * @property string $avatar_color
 * @property bool $favorite
 * @property string $instructions
 * @property string $prompt_mode
 * @property string $prompt
 * @property string|null $provider_model_id
 * @property string|null $fallback_model_id
 * @property string|null $effort
 * @property bool $show_reasoning
 * @property int $max_output_tokens
 * @property list<string> $tools
 * @property array<string, mixed> $settings
 * @property string|null $published_version_id
 * @property bool $prompt_outdated
 * @property Carbon|null $archived_at
 * @property Carbon $updated_at
 * @property-read ProviderModel|null $model
 * @property-read ProviderModel|null $fallbackModel
 * @property-read AgentVersion|null $publishedVersion
 */
class Agent extends DomainModel
{
    use BelongsToTenant;

    public const MODE_GENERATED = 'gerado';

    public const MODE_MANUAL = 'manual';

    /** Campos do rascunho que entram numa versão (e que a tela compara com a publicada). */
    public const VERSIONED = ['name', 'role', 'instructions', 'prompt_mode', 'prompt', 'provider_model_id', 'fallback_model_id',
        'effort', 'show_reasoning', 'max_output_tokens', 'tools', 'settings'];

    protected $fillable = ['tenant_id', 'key', 'name', 'role', 'avatar_shape', 'avatar_color', 'favorite', 'instructions', 'prompt_mode', 'prompt',
        'provider_model_id', 'fallback_model_id', 'effort', 'show_reasoning', 'max_output_tokens', 'tools', 'settings', 'prompt_outdated'];

    protected $attributes = ['tools' => '[]', 'settings' => '{}', 'instructions' => '', 'prompt' => '', 'role' => '',
        'prompt_mode' => self::MODE_GENERATED, 'show_reasoning' => true, 'max_output_tokens' => 4096, 'favorite' => false,
        'avatar_shape' => 'gota', 'avatar_color' => '#4fbfa8', 'prompt_outdated' => false];

    protected function casts(): array
    {
        return [
            'favorite' => 'boolean',
            'show_reasoning' => 'boolean',
            'prompt_outdated' => 'boolean',
            'max_output_tokens' => 'integer',
            'tools' => 'array',
            'settings' => 'array',
            'archived_at' => 'datetime',
        ];
    }

    /** @param Builder<Agent> $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('archived_at');
    }

    /** @return BelongsTo<ProviderModel, $this> */
    public function model(): BelongsTo
    {
        return $this->belongsTo(ProviderModel::class, 'provider_model_id');
    }

    /** @return BelongsTo<ProviderModel, $this> */
    public function fallbackModel(): BelongsTo
    {
        return $this->belongsTo(ProviderModel::class, 'fallback_model_id');
    }

    /** @return BelongsTo<AgentVersion, $this> */
    public function publishedVersion(): BelongsTo
    {
        return $this->belongsTo(AgentVersion::class, 'published_version_id');
    }

    /** @return HasMany<AgentVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(AgentVersion::class);
    }

    /** O rascunho difere da versão publicada (ou ainda não há versão)? */
    public function hasUnpublishedChanges(): bool
    {
        $published = $this->publishedVersion;
        if ($published === null) {
            return true;
        }
        foreach (self::VERSIONED as $field) {
            if ($this->getAttribute($field) != $published->getAttribute($field)) {
                return true;
            }
        }

        return false;
    }
}
