<?php

namespace App\Http\Controllers\App;

use App\Domain\Panel\AuditLogger;
use App\Domain\Panel\TwoFactor;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Configuração do app autenticador. O segredo novo fica na sessão até o usuário confirmar um código;
 * os códigos de recuperação são mostrados uma única vez (flash).
 */
final class TwoFactorController
{
    private const SETUP = 'two_factor.setup_secret';

    public function __construct(private readonly TwoFactor $twoFactor, private readonly AuditLogger $audit) {}

    public function show(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $enabled = $this->twoFactor->isEnabled($user);

        $secret = null;
        if (! $enabled) {
            $secret = $request->session()->get(self::SETUP);
            if (! is_string($secret)) {
                $secret = $this->twoFactor->newSecret();
                $request->session()->put(self::SETUP, $secret);
            }
        }

        return Inertia::render('Auth/TwoFactorSetup', [
            'enabled' => $enabled,
            'required' => (bool) config('ane.panel.require_mfa'),
            'secret' => $secret,
            'otpauthUrl' => $secret !== null ? $this->twoFactor->otpauthUrl($user, $secret) : null,
            'remainingRecoveryCodes' => $enabled ? $this->twoFactor->remainingRecoveryCodes($user) : 0,
            'recoveryCodes' => $request->session()->get('recovery_codes'),
        ]);
    }

    public function confirm(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate(['code' => ['required', 'string', 'max:16']]);
        $secret = $request->session()->get(self::SETUP);

        if ($this->twoFactor->isEnabled($user) || ! is_string($secret)) {
            return redirect()->route('security.two-factor');
        }
        if (! $this->twoFactor->verify($user, $data['code'], $secret)) {
            throw ValidationException::withMessages(['code' => 'Código inválido. Confira o horário do celular e tente de novo.']);
        }

        $codes = $this->twoFactor->enable($user, $secret);
        $request->session()->forget(self::SETUP);
        $this->audit->log('enable_2fa', $user, user: $user);

        return redirect()->route('security.two-factor')->with('recovery_codes', $codes)->with('status', 'Autenticação em duas etapas ativada.');
    }

    public function regenerate(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate(['code' => ['required', 'string', 'max:16']]);
        if (! $this->twoFactor->isEnabled($user) || ! $this->twoFactor->verify($user, $data['code'])) {
            throw ValidationException::withMessages(['code' => 'Código inválido.']);
        }

        $codes = $this->twoFactor->regenerateRecoveryCodes($user);
        $this->audit->log('regenerate_recovery_codes', $user, user: $user);

        return redirect()->route('security.two-factor')->with('recovery_codes', $codes)->with('status', 'Novos códigos de recuperação gerados.');
    }
}
