<?php

namespace Tests\Support;

use App\Domain\Panel\Role;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Filament\Facades\Filament;

/** Utilidades dos testes do painel. */
final class Panel
{
    /** @param array<string, mixed> $attributes */
    public static function user(Role $role = Role::Admin, array $attributes = [], ?Tenant $tenant = null): User
    {
        $user = User::factory()->create(['role' => $role, ...$attributes]);
        if ($tenant !== null) {
            $user->tenants()->attach($tenant->id);
        }

        return $user->fresh() ?? $user; // com todas as colunas (modo estrito do Eloquent)
    }

    /** Equivale ao que o painel faz numa requisição em /admin/{slug}: tenant do Filament + TenantContext. */
    public static function enter(Tenant $tenant): void
    {
        Filament::setCurrentPanel('admin');
        Filament::setTenant($tenant);
        Filament::bootCurrentPanel();
        app(TenantContext::class)->set($tenant);
    }
}
