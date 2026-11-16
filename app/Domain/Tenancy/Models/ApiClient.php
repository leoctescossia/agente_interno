<?php

namespace App\Domain\Tenancy\Models;

use App\Domain\Support\DomainModel;
use App\Domain\Tenancy\BelongsToTenant;
use Illuminate\Support\Carbon;

/**
 * Sistema chamador autenticado por chave de API.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string $key_prefix
 * @property string $key_hash
 * @property string|null $callback_url
 * @property list<string>|null $callback_secrets
 * @property list<string> $scopes
 * @property int|null $rate_limit_per_minute
 * @property Carbon|null $revoked_at
 * @property Carbon|null $last_used_at
 * @property-read Tenant $tenant
 */
class ApiClient extends DomainModel
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'name', 'key_prefix', 'key_hash', 'callback_url', 'callback_secrets', 'scopes', 'rate_limit_per_minute'];

    protected $hidden = ['key_hash', 'callback_secrets'];

    protected $attributes = ['scopes' => '[]'];

    protected function casts(): array
    {
        return [
            'callback_secrets' => 'encrypted:array',
            'scopes' => 'array',
            'revoked_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function rateLimitPerMinute(): int
    {
        return $this->rate_limit_per_minute ?? (int) config('ane.rate_limit.default_per_minute');
    }
}
