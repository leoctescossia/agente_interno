<?php

namespace Tests\Support;

use App\Domain\Panel\Role;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;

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
}
