<?php

namespace App\Models;

use App\Domain\Panel\Role;
use App\Domain\Tenancy\Models\Tenant;
use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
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
class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery, HasTenants
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, InteractsWithAppAuthentication, InteractsWithAppAuthenticationRecovery, Notifiable;

    protected $fillable = ['name', 'email', 'password', 'role', 'can_reveal_pii', 'active'];

    protected $hidden = ['password', 'remember_token'];

    protected $attributes = ['role' => 'leitura', 'can_reveal_pii' => false, 'active' => true];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => Role::class,
            'can_reveal_pii' => 'boolean',
            'active' => 'boolean',
        ];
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

    /** Pode operar conversas (handoff, edição de estado, reentrega, simulador, dry-run). */
    public function canOperate(): bool
    {
        return $this->role === Role::Admin || $this->role === Role::Operador;
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->active;
    }

    /** @return Collection<int, Tenant> */
    public function getTenants(Panel $panel): Collection
    {
        return $this->accessibleTenants();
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
