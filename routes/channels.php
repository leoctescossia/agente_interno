<?php

use App\Domain\Ai\Runtime\Models\Execution;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (string) $user->id === (string) $id;
});

// Execuções ao vivo (docs/AGENTES.md §9): só quem tem acesso ao tenant.
Broadcast::channel('tenant.{tenantId}.executions', function (User $user, string $tenantId) {
    $tenant = app(TenantContext::class)->runAsSystem(fn () => Tenant::query()->find($tenantId));

    return $tenant !== null && $user->active && $user->canAccessTenant($tenant);
});

Broadcast::channel('execution.{executionId}', function (User $user, string $executionId) {
    return app(TenantContext::class)->runAsSystem(function () use ($user, $executionId): bool {
        $execution = Execution::query()->find($executionId);
        $tenant = $execution !== null ? Tenant::query()->find($execution->tenant_id) : null;

        return $tenant !== null && $user->active && $user->canAccessTenant($tenant);
    });
});
