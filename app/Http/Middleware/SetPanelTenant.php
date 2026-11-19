<?php

namespace App\Http\Middleware;

use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Painel: o tenant escolhido na URL (/admin/{slug}) vira o TenantContext da requisição,
 * e o escopo global dos models filtra tudo por ele, como na API.
 */
final class SetPanelTenant
{
    public function __construct(private readonly TenantContext $tenants) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tenant = Filament::getTenant();
        if ($tenant instanceof Tenant) {
            $this->tenants->set($tenant);
        }

        return $next($request);
    }
}
