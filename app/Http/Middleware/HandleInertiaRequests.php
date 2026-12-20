<?php

namespace App\Http\Middleware;

use App\Domain\Ai\Management\Models\ManagementProposal;
use App\Domain\Tenancy\Models\Tenant;
use App\Http\Controllers\App\TeamController;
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
            'realtime' => fn () => $this->realtime($request),
            // Propostas dos gerentes esperando decisão (selo no menu Gestão).
            'pendingProposals' => fn (): int => $request->attributes->get('panel_tenant') instanceof Tenant
                ? ManagementProposal::query()->where('status', ManagementProposal::PENDING)->count() : 0,
            // Avisos sobre agentes, em todas as telas (D-151).
            'agentAlerts' => fn (): array => $request->attributes->get('panel_tenant') instanceof Tenant ? TeamController::openAlerts() : [],
            'flash' => [
                'status' => fn () => $request->session()->get('status'),
                'error' => fn () => $request->session()->get('error'),
                'result' => fn () => $request->session()->get('result'),
            ],
        ];
    }

    /**
     * Onde o navegador conecta no Reverb. Por padrão, a mesma origem do painel (o nginx de produção
     * encaminha /app e /apps para o Reverb); em desenvolvimento, ANE_REVERB_PUBLIC_PORT aponta para o reverb:start.
     *
     * @return array{key: string, host: string, port: int, scheme: string}|null
     */
    private function realtime(Request $request): ?array
    {
        $key = (string) config('broadcasting.connections.reverb.key');
        if (config('broadcasting.default') !== 'reverb' || $key === '' || ! $request->user() instanceof User) {
            return null;
        }
        $public = (array) config('ane.panel.realtime');

        return [
            'key' => $key,
            'host' => (string) ($public['host'] ?? null ?: $request->getHost()),
            'port' => (int) ($public['port'] ?? null ?: $request->getPort()),
            'scheme' => (string) ($public['scheme'] ?? null ?: $request->getScheme()),
        ];
    }
}
