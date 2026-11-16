<?php

namespace App\Domain\Tenancy\Models;

use App\Domain\Support\DomainModel;

/**
 * @property string $id
 * @property string $slug
 * @property string $name
 * @property array<string, mixed> $settings
 * @property string $status
 */
class Tenant extends DomainModel
{
    protected $fillable = ['slug', 'name', 'settings', 'status'];

    protected $attributes = ['settings' => '{}', 'status' => 'active'];

    protected function casts(): array
    {
        return ['settings' => 'array'];
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /**
     * Valor de configuração do tenant, com fallback para config('ane.<key>').
     */
    public function setting(string $key): mixed
    {
        return data_get($this->settings, $key, config('ane.'.$key));
    }
}
