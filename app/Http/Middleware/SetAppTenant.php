<?php

namespace App\Http\Middleware;

use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Painel React: o tenant da URL (/painel/{tenant}) vira o TenantContext da requisição, como na API.
 * Sem acesso ao tenant: 404 (não revela que ele existe).
 */
final class SetAppTenant
{
    public function __construct(private readonly TenantContext $tenants) {}

    public function handle(Request $request, Closure $next): Response
    {
        $slug = $request->route('tenant');
        $user = $request->user();

        $tenant = $this->tenants->runAsSystem(fn () => is_string($slug) ? Tenant::query()->where('slug', $slug)->first() : null);
        abort_unless($tenant instanceof Tenant && $user instanceof User && $user->canAccessTenant($tenant), 404);

        $this->tenants->set($tenant);
        $request->attributes->set('panel_tenant', $tenant);
        $request->route()?->forgetParameter('tenant');

        return $next($request);
    }
}
