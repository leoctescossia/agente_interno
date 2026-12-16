<?php

namespace App\Http\Middleware;

use App\Domain\Panel\TwoFactor;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Usuário do painel: ativo e, quando o 2FA é obrigatório, com o app autenticador configurado.
 * A verificação do código acontece no login (AuthController), antes de a sessão existir.
 */
final class EnsurePanelUser
{
    public function __construct(private readonly TwoFactor $twoFactor) {}

    public function handle(Request $request, Closure $next, string $mode = 'full'): Response
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->active) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();

            return redirect()->route('login');
        }

        if ($mode === 'full' && config('ane.panel.require_mfa') && ! $this->twoFactor->isEnabled($user)) {
            return redirect()->route('security.two-factor');
        }

        return $next($request);
    }
}
