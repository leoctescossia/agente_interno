<?php

namespace App\Models;

use App\Domain\Panel\Role;
use App\Domain\Tenancy\Models\Tenant;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;

/**
 * Usuário do painel. Perfil global (admin, operador, leitura) + permissão separada para revelar dados pessoais.
 * Admin enxerga todos os tenants; os demais só os vinculados em tenant_user.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Role $role
 * @property bool $can_reveal_pii
 * @property bool $active
 * @property-read Collection<int, Tenant> $tenants
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected $fillable = ['name', 'email', 'password', 'role', 'can_reveal_pii', 'active'];

    protected $hidden = ['password', 'remember_token', 'app_authentication_secret', 'app_authentication_recovery_codes'];

    protected $attributes = ['role' => 'leitura', 'can_reveal_pii' => false, 'active' => true];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => Role::class,
            'can_reveal_pii' => 'boolean',
            'active' => 'boolean',
            'app_authentication_secret' => 'encrypted',
            'app_authentication_recovery_codes' => 'encrypted:array',
        ];
    }

    /** Segredo TOTP do 2FA (cifrado). Colunas e formatos herdados do painel antigo (D-106). */
    public function getAppAuthenticationSecret(): ?string
    {
        $secret = $this->getAttribute('app_authentication_secret');

        return is_string($secret) ? $secret : null;
    }

    public function saveAppAuthenticationSecret(#[\SensitiveParameter] ?string $secret): void
    {
        $this->setAttribute('app_authentication_secret', $secret);
        $this->save();
    }

    /** @return list<string>|null hashes dos códigos de recuperação */
    public function getAppAuthenticationRecoveryCodes(): ?array
    {
        $codes = $this->getAttribute('app_authentication_recovery_codes');

        return is_array($codes) ? array_values(array_map('strval', $codes)) : null;
    }

    /** @param list<string>|null $codes */
    public function saveAppAuthenticationRecoveryCodes(#[\SensitiveParameter] ?array $codes): void
    {
        $this->setAttribute('app_authentication_recovery_codes', $codes);
        $this->save();
    }

    /** @return BelongsToMany<Tenant, $this> */
    public function tenants(): BelongsToMany
    {
        return $this->belongsToMany(Tenant::class);
    }

    public function isAdmin(): bool
    {
        return $this->role === Role::Admin;
    }

    /** Pode operar conversas (edição de estado, reentrega, simulador, dry-run). */
    public function canOperate(): bool
    {
        return $this->role === Role::Admin || $this->role === Role::Operador;
    }

    /**
     * Tenants que o usuário pode abrir no painel (admin: todos).
     *
     * @return Collection<int, Tenant>
     */
    public function accessibleTenants(): Collection
    {
        /** @var Collection<int, Tenant> */
        return $this->isAdmin() ? Tenant::query()->orderBy('name')->get() : $this->tenants()->orderBy('name')->get();
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return $tenant instanceof Tenant
            && ($this->isAdmin() || $this->tenants()->whereKey($tenant->getKey())->exists());
    }
}
