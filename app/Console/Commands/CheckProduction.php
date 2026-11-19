<?php

namespace App\Console\Commands;

use App\Console\SchedulerHeartbeat;
use App\Domain\Llm\Models\ModelPrice;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Lista de verificação antes (e depois) de subir em produção. FALHA = não suba; AVISO = decida conscientemente.
 * Inclui um teste de ida e volta no disco de mídia: grava, lê e compara (pega, por exemplo, provedor S3 que
 * devolve o objeto ainda cifrado quando a criptografia no servidor está ligada).
 */
#[Signature('ane:check-production {--skip-storage : não testar gravação no disco de mídia}')]
#[Description('Confere a configuração de produção (segurança, armazenamento, filas, modelo)')]
final class CheckProduction extends Command
{
    /** @var list<array{string, string, string}> */
    private array $results = [];

    public function handle(Migrator $migrator): int
    {
        $this->app();
        $this->secrets();
        $this->panel();
        $this->infrastructure($migrator);
        $this->storage();
        $this->llm();
        $this->observability();

        $this->table(['', 'Item', 'Detalhe'], array_map(fn ($r) => [$r[0], $r[1], $r[2]], $this->results));
        $failures = count(array_filter($this->results, fn ($r) => $r[0] === 'FALHA'));
        $warnings = count(array_filter($this->results, fn ($r) => $r[0] === 'AVISO'));
        $this->line("Falhas: $failures · avisos: $warnings");

        return $failures > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function check(bool $ok, string $item, string $detail, bool $warnOnly = false): void
    {
        $this->results[] = [$ok ? 'ok' : ($warnOnly ? 'AVISO' : 'FALHA'), $item, $ok ? '' : $detail];
    }

    private function app(): void
    {
        $this->check(app()->isProduction(), 'APP_ENV=production', 'ambiente: '.app()->environment());
        $this->check(! config('app.debug'), 'APP_DEBUG=false', 'debug ligado expõe stack traces e dados');
        $this->check(str_starts_with((string) config('app.url'), 'https://'), 'APP_URL com https', (string) config('app.url'));
        $this->check((bool) config('session.secure'), 'SESSION_SECURE_COOKIE=true', 'cookie de sessão sem a flag Secure');
        $this->check((bool) config('session.encrypt'), 'SESSION_ENCRYPT=true', 'sessão gravada sem criptografia', warnOnly: true);
        $this->check(filled(config('ane.trusted_proxies')), 'ANE_TRUSTED_PROXIES', 'atrás de balanceador, defina os proxies (IP da auditoria, HTTPS)', warnOnly: true);
    }

    private function secrets(): void
    {
        $this->check(filled(config('app.key')), 'APP_KEY', 'sem chave: nada criptografado funciona');
        $this->check(strlen((string) config('ane.api_keys.pepper')) >= 32, 'ANE_API_KEY_PEPPER (32+ caracteres)', 'pepper ausente ou curto');
    }

    private function panel(): void
    {
        $this->check((bool) config('ane.panel.require_mfa'), 'ANE_PANEL_REQUIRE_MFA=true', '2FA do painel desligado');
        $admins = User::query()->where('role', 'admin')->where('active', true)->get();
        $this->check($admins->isNotEmpty(), 'admin ativo no painel', 'crie com ane:user:create --role=admin', warnOnly: true);
        $this->check($admins->every(fn (User $u) => $u->getAppAuthenticationSecret() !== null), 'admins com 2FA configurado',
            'sem 2FA: '.$admins->filter(fn (User $u) => $u->getAppAuthenticationSecret() === null)->pluck('email')->implode(', '), warnOnly: true);
    }

    private function infrastructure(Migrator $migrator): void
    {
        $this->check(config('queue.default') === 'redis', 'QUEUE_CONNECTION=redis', 'filas: '.config('queue.default'));
        $this->check(config('cache.default') === 'redis', 'CACHE_STORE=redis', 'cache: '.config('cache.default'));

        try {
            $files = array_keys($migrator->getMigrationFiles([database_path('migrations')]));
            $pending = array_diff($files, $migrator->getRepository()->getRan());
            $this->check($pending === [], 'migrations aplicadas', count($pending).' pendente(s): php artisan migrate --force');
        } catch (Throwable $e) {
            $this->check(false, 'banco de dados', $e->getMessage());
        }

        $last = SchedulerHeartbeat::last();
        $this->check($last !== null && now()->getTimestamp() - $last < 180, 'scheduler rodando', 'sem batimento recente: rode schedule:work (sweepers, expurgo)', warnOnly: true);
    }

    private function storage(): void
    {
        $diskName = (string) config('ane.media.disk');
        $driver = config("filesystems.disks.$diskName.driver");
        $this->check($driver === 's3', 'mídia em S3 (ANE_MEDIA_DISK=media_s3)', "disco `$diskName` ($driver): só um servidor e sem criptografia em repouso", warnOnly: true);
        if ($driver === 's3') {
            $this->check(filled(config("filesystems.disks.$diskName.bucket")), 'ANE_S3_BUCKET', 'bucket não definido');
            $this->check(filled(config("filesystems.disks.$diskName.options.ServerSideEncryption")), 'criptografia no servidor (ANE_S3_SSE)', 'objetos sem SSE', warnOnly: true);
        }

        if ($this->option('skip-storage')) {
            return;
        }
        try {
            $disk = Storage::disk($diskName);
            $path = '_healthcheck/'.Str::uuid7();
            $bytes = random_bytes(4096);
            $disk->put($path, $bytes);
            $same = $disk->get($path) === $bytes;
            $disk->delete($path);
            $this->check($same, 'mídia: gravar, ler e comparar', 'o conteúdo lido difere do gravado (SSE mal suportada pelo provedor?)');
        } catch (Throwable $e) {
            $this->check(false, 'mídia: gravar, ler e comparar', Str::limit($e->getMessage(), 160));
        }
    }

    private function llm(): void
    {
        $this->check(filled(config('ane.llm.openai.api_key')), 'OPENAI_API_KEY', 'sem chave o núcleo não responde');
        /** @var array<string, array{model: string}> $slots */
        $slots = config('ane.llm.slots');
        $models = array_unique([...array_column($slots, 'model'), (string) config('ane.llm.embeddings.model')]);
        $withoutPrice = array_values(array_filter($models, fn (string $m) => ! ModelPrice::query()->where('model', $m)
            ->where('valid_from', '<=', now())->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>', now()))->exists()));
        $this->check($withoutPrice === [], 'preço dos modelos (ane:llm:price)', 'custos ficam nulos para: '.implode(', ', $withoutPrice), warnOnly: true);
    }

    private function observability(): void
    {
        $channels = config('logging.default') === 'stack' ? (array) config('logging.channels.stack.channels') : [config('logging.default')];
        $this->check(in_array('json', $channels, true), 'logs em JSON (LOG_STACK=json)', 'canais: '.implode(', ', $channels), warnOnly: true);
        $this->check(config('logging.channels.json.level') !== 'debug', 'LOG_LEVEL acima de debug', 'debug gera volume e pode expor conteúdo', warnOnly: true);
        $this->check(filled(config('sentry.dsn')), 'Sentry (SENTRY_LARAVEL_DSN)', 'erros só nos logs', warnOnly: true);
    }
}
