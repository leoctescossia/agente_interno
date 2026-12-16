<?php

namespace App\Domain\Panel;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use SensitiveParameter;

/**
 * 2FA por app autenticador (TOTP) do painel. Usa as MESMAS colunas e formatos do Filament
 * (segredo cifrado, códigos de recuperação com hash), para o mesmo usuário entrar nos dois painéis
 * enquanto o Filament não é removido (docs/AGENTES.md, fase F).
 */
final class TwoFactor
{
    private const WINDOW = 1; // 30 s para cada lado

    private const RECOVERY_CODES = 8;

    public function __construct(private readonly Google2FA $google2fa) {}

    public function isEnabled(User $user): bool
    {
        return filled($user->getAppAuthenticationSecret());
    }

    public function newSecret(): string
    {
        return $this->google2fa->generateSecretKey(32);
    }

    public function otpauthUrl(User $user, #[SensitiveParameter] string $secret): string
    {
        return $this->google2fa->getQRCodeUrl((string) config('app.name'), $user->email, $secret);
    }

    /**
     * Confere o código e impede reutilizar o mesmo código (ou um mais antigo) dentro da janela.
     */
    public function verify(User $user, #[SensitiveParameter] string $code, #[SensitiveParameter] ?string $secret = null): bool
    {
        $secret ??= $user->getAppAuthenticationSecret();
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if ($secret === null || ! preg_match('/^\d{6}$/', $code)) {
            return false;
        }

        $key = 'panel:2fa:last:'.$user->id;
        $last = Cache::get($key);
        $timestamp = $this->google2fa->verifyKeyNewer($secret, $code, is_numeric($last) ? (int) $last : 0, self::WINDOW); // o Redis devolve números como texto
        if ($timestamp === false) {
            return false;
        }

        Cache::put($key, $timestamp === true ? $this->google2fa->getTimestamp() : $timestamp, now()->addMinutes(5));

        return true;
    }

    /** @return list<string> códigos em texto puro, mostrados UMA vez */
    public function enable(User $user, #[SensitiveParameter] string $secret): array
    {
        $codes = $this->generateRecoveryCodes();
        DB::transaction(function () use ($user, $secret, $codes): void {
            $user->saveAppAuthenticationSecret($secret);
            $user->saveAppAuthenticationRecoveryCodes(array_map(fn (string $c): string => Hash::make($c), $codes));
        });

        return $codes;
    }

    /** @return list<string> */
    public function regenerateRecoveryCodes(User $user): array
    {
        $codes = $this->generateRecoveryCodes();
        $user->saveAppAuthenticationRecoveryCodes(array_map(fn (string $c): string => Hash::make($c), $codes));

        return $codes;
    }

    /** Consome um código de recuperação (uso único). */
    public function useRecoveryCode(User $user, #[SensitiveParameter] string $code): bool
    {
        $code = trim($code);
        if ($code === '') {
            return false;
        }

        return DB::transaction(function () use ($user, $code): bool {
            $fresh = User::query()->lockForUpdate()->findOrFail($user->id);
            $hashes = $fresh->getAppAuthenticationRecoveryCodes() ?? [];
            foreach ($hashes as $i => $hash) {
                if (Hash::check($code, $hash)) {
                    unset($hashes[$i]);
                    $fresh->saveAppAuthenticationRecoveryCodes(array_values($hashes));

                    return true;
                }
            }

            return false;
        });
    }

    public function remainingRecoveryCodes(User $user): int
    {
        return count($user->getAppAuthenticationRecoveryCodes() ?? []);
    }

    /** @return list<string> */
    private function generateRecoveryCodes(): array
    {
        return array_map(fn (): string => Str::random(10).'-'.Str::random(10), range(1, self::RECOVERY_CODES));
    }
}
