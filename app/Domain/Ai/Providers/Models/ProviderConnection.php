<?php

namespace App\Domain\Ai\Providers\Models;

use App\Domain\Ai\Providers\ProviderType;
use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Conexão com um provedor de modelos, por tenant. A chave fica cifrada e nunca sai para o painel.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property ProviderType $type
 * @property string|null $base_url
 * @property string|null $api_key
 * @property array<string, mixed> $settings
 * @property string $status
 * @property Carbon|null $last_checked_at
 * @property string|null $last_error
 */
class ProviderConnection extends DomainModel
{
    use BelongsToTenant;

    public const STATUS_UNCHECKED = 'unchecked';

    public const STATUS_OK = 'ok';

    public const STATUS_ERROR = 'error';

    /** settings.key_source: a chave vem do .env do servidor (ane.provider_keys) e não fica no banco. */
    public const KEY_FROM_SERVER = 'server';

    protected $fillable = ['tenant_id', 'name', 'type', 'base_url', 'api_key', 'settings', 'status', 'last_checked_at', 'last_error'];

    protected $hidden = ['api_key'];

    protected $attributes = ['settings' => '{}', 'status' => self::STATUS_UNCHECKED];

    protected function casts(): array
    {
        return [
            'type' => ProviderType::class,
            'api_key' => 'encrypted',
            'settings' => 'array',
            'last_checked_at' => 'datetime',
        ];
    }

    /** @return HasMany<ProviderModel, $this> */
    public function models(): HasMany
    {
        return $this->hasMany(ProviderModel::class, 'connection_id');
    }

    public function baseUrl(): ?string
    {
        $url = $this->base_url !== null && $this->base_url !== '' ? $this->base_url : $this->type->defaultBaseUrl();

        return $url !== null ? rtrim($url, '/') : null;
    }

    public function usesServerKey(): bool
    {
        return ($this->settings['key_source'] ?? null) === self::KEY_FROM_SERVER;
    }

    /** Chave usada nas chamadas: a do .env do servidor ou a guardada (cifrada) na conexão. */
    public function apiKey(): ?string
    {
        return $this->usesServerKey() ? $this->type->serverKey() : $this->api_key;
    }

    /** Chave mascarada para exibição. */
    public function maskedKey(): ?string
    {
        $key = $this->apiKey();
        if ($key === null || $key === '') {
            return null;
        }

        return mb_strlen($key) <= 8 ? '••••' : mb_substr($key, 0, 4).'••••'.mb_substr($key, -4);
    }
}
