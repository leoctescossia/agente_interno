<?php

namespace App\Domain\Tenancy;

use App\Domain\Tenancy\Exceptions\MissingTenantContext;
use App\Domain\Tenancy\Models\Tenant;
use Closure;

/**
 * Tenant da execução atual (request HTTP ou job).
 *
 * Registrado como "scoped": o container o descarta ao fim de cada request e de cada job,
 * então um tenant nunca "vaza" para a próxima execução do mesmo worker.
 *
 * Modo sistema: só para código de infraestrutura que precisa atravessar tenants
 * (sweepers, comandos de manutenção). Deve ser sempre explícito e de curta duração.
 */
final class TenantContext
{
    private ?Tenant $tenant = null;

    private int $systemDepth = 0;

    public function set(Tenant $tenant): void
    {
        $this->tenant = $tenant;
    }

    public function clear(): void
    {
        $this->tenant = null;
    }

    public function current(): ?Tenant
    {
        return $this->tenant;
    }

    public function tenant(): Tenant
    {
        return $this->tenant ?? throw new MissingTenantContext;
    }

    public function id(): string
    {
        return $this->tenant()->id;
    }

    public function isSystem(): bool
    {
        return $this->systemDepth > 0;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function runAs(Tenant $tenant, Closure $callback): mixed
    {
        $previous = $this->tenant;
        $previousDepth = $this->systemDepth;
        $this->tenant = $tenant;
        $this->systemDepth = 0;

        try {
            return $callback();
        } finally {
            $this->tenant = $previous;
            $this->systemDepth = $previousDepth;
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function runAsSystem(Closure $callback): mixed
    {
        $this->systemDepth++;

        try {
            return $callback();
        } finally {
            $this->systemDepth--;
        }
    }
}
