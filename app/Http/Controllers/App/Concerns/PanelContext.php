<?php

namespace App\Http\Controllers\App\Concerns;

use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Http\Request;

/** Usuário, perfil e tenant da requisição do painel. */
trait PanelContext
{
    protected function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    protected function ensureAdmin(Request $request): void
    {
        abort_unless($this->user($request)->isAdmin(), 403);
    }

    protected function ensureOperator(Request $request): void
    {
        abort_unless($this->user($request)->canOperate(), 403);
    }

    protected function tenant(): Tenant
    {
        return app(TenantContext::class)->tenant();
    }

    protected function panelUrl(string $path = ''): string
    {
        return '/painel/'.$this->tenant()->slug.($path !== '' ? '/'.ltrim($path, '/') : '');
    }
}
