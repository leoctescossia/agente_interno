<?php

namespace App\Http\Middleware;

use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Middleware;

/**
 * Dados compartilhados com todas as páginas do painel React (docs/AGENTES.md §10).
 */
class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    /** @return array<string, mixed> */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'appName' => config('app.name'),
            'auth' => [
                'user' => $user instanceof User ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->role->value,
                    'canRevealPii' => $user->can_reveal_pii,
                    'canOperate' => $user->canOperate(),
                    'isAdmin' => $user->isAdmin(),
                    'twoFactorEnabled' => filled($user->getAppAuthenticationSecret()),
                ] : null,
            ],
            'tenants' => fn () => $user instanceof User
                ? $user->accessibleTenants()->map(fn (Tenant $t): array => ['slug' => $t->slug, 'name' => $t->name])->values()
                : [],
            // Preguiçoso: o tenant é resolvido depois, pelo SetAppTenant (middleware da rota).
            'tenant' => function () use ($request): ?array {
                $tenant = $request->attributes->get('panel_tenant');

                return $tenant instanceof Tenant ? ['slug' => $tenant->slug, 'name' => $tenant->name] : null;
            },
            'flash' => [
                'status' => fn () => $request->session()->get('status'),
                'error' => fn () => $request->session()->get('error'),
                'result' => fn () => $request->session()->get('result'),
            ],
        ];
    }
}
