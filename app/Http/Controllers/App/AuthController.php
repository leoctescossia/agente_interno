<?php

namespace App\Http\Controllers\App;

use App\Domain\Panel\AuditLogger;
use App\Domain\Panel\TwoFactor;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Login do painel em duas etapas: senha → (se houver 2FA) código do app ou de recuperação.
 * A sessão autenticada só é criada depois do segundo fator.
 */
final class AuthController
{
    private const PENDING = 'login.pending';

    public function __construct(private readonly TwoFactor $twoFactor, private readonly AuditLogger $audit) {}

    public function show(): Response
    {
        return Inertia::render('Auth/Login');
    }

    public function login(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
            'remember' => ['boolean'],
        ]);

        $key = 'panel-login:'.mb_strtolower($data['email']).'|'.$request->ip();
        $this->throttle($key, 'email');

        $user = User::query()->where('email', $data['email'])->first();
        if (! $user instanceof User || ! $user->active || ! Hash::check($data['password'], $user->password)) {
            RateLimiter::hit($key, 60);
            throw ValidationException::withMessages(['email' => 'E-mail ou senha incorretos.']);
        }
        RateLimiter::clear($key);

        if ($this->twoFactor->isEnabled($user)) {
            $request->session()->put(self::PENDING, ['id' => $user->id, 'remember' => (bool) ($data['remember'] ?? false), 'at' => now()->getTimestamp()]);

            return redirect()->route('login.two-factor');
        }

        return $this->complete($request, $user, (bool) ($data['remember'] ?? false));
    }

    public function showTwoFactor(Request $request): Response|RedirectResponse
    {
        if ($this->pendingUser($request) === null) {
            return redirect()->route('login');
        }

        return Inertia::render('Auth/TwoFactorChallenge');
    }

    public function verifyTwoFactor(Request $request): RedirectResponse
    {
        $user = $this->pendingUser($request);
        if ($user === null) {
            return redirect()->route('login');
        }

        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:32'],
            'recovery_code' => ['nullable', 'string', 'max:64'],
        ]);

        $key = 'panel-2fa:'.$user->id;
        $field = filled($data['recovery_code'] ?? null) ? 'recovery_code' : 'code';
        $this->throttle($key, $field);

        $ok = $field === 'recovery_code'
            ? $this->twoFactor->useRecoveryCode($user, (string) $data['recovery_code'])
            : $this->twoFactor->verify($user, (string) ($data['code'] ?? ''));

        if (! $ok) {
            RateLimiter::hit($key, 60);
            throw ValidationException::withMessages([$field => 'Código inválido.']);
        }
        RateLimiter::clear($key);

        /** @var array{remember: bool} $pending */
        $pending = $request->session()->pull(self::PENDING);
        if ($field === 'recovery_code') {
            $this->audit->log('use_recovery_code', $user, user: $user);
        }

        return $this->complete($request, $user, $pending['remember']);
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    private function complete(Request $request, User $user, bool $remember): RedirectResponse
    {
        Auth::guard('web')->login($user, $remember);
        $request->session()->regenerate();

        return redirect()->intended(route('panel.home'));
    }

    private function pendingUser(Request $request): ?User
    {
        $pending = $request->session()->get(self::PENDING);
        $startedAt = is_array($pending) && is_int($pending['at'] ?? null) ? $pending['at'] : 0;
        if (! is_array($pending) || now()->getTimestamp() - $startedAt > 600) { // 10 min para digitar o código
            $request->session()->forget(self::PENDING);

            return null;
        }
        $user = User::query()->find($pending['id'] ?? null);

        return $user instanceof User && $user->active ? $user : null;
    }

    private function throttle(string $key, string $field): void
    {
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages([
                $field => 'Muitas tentativas. Tente de novo em '.RateLimiter::availableIn($key).' s.',
            ]);
        }
    }
}
