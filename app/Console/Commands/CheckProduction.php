<?php

namespace App\Console\Commands;

use App\Console\SchedulerHeartbeat;
use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Providers\Models\ProviderConnection;
use App\Domain\Ai\Providers\ProviderType;
use App\Domain\Ai\Workflows\Models\Workflow;
use App\Domain\Bitrix\Models\BitrixSettings;
use App\Domain\Llm\Models\ModelPrice;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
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
        $this->claudeCode();
        $this->panelAssets();
        $this->realtime();
        $this->tenants();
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
        $this->check(filled(config('ane.llm.openai.api_key')), 'OPENAI_API_KEY', 'sem chave não há análise de mídia nem embeddings da base (os agentes usam os provedores do painel)');
        /** @var array<string, array{model: string}> $slots */
        $slots = config('ane.llm.slots');
        $models = array_unique([...array_column($slots, 'model'), (string) config('ane.llm.embeddings.model')]);
        $withoutPrice = array_values(array_filter($models, fn (string $m) => ! ModelPrice::query()->where('model', $m)
            ->where('valid_from', '<=', now())->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>', now()))->exists()));
        $this->check($withoutPrice === [], 'preço dos modelos (ane:llm:price)', 'custos ficam nulos para: '.implode(', ', $withoutPrice), warnOnly: true);
    }

    /** Claude Code com o plano do claude.ai é só para uso pessoal (D-118); liberado para teste vira aviso. */
    private function claudeCode(): void
    {
        $testing = (bool) config('ane.claude_code.allow_production');
        $this->check(! config('ane.claude_code.enabled'), 'ANE_CLAUDE_CODE_ENABLED=false', 'o login do plano do claude.ai não pode atender um serviço: use chave de API', warnOnly: $testing);
        $connections = app(TenantContext::class)->runAsSystem(fn () => ProviderConnection::query()->where('type', ProviderType::ClaudeCode)->count());
        $this->check($connections === 0, 'sem conexões "Claude Code (plano pessoal)"', "$connections conexão(ões): troque os agentes para um provedor com chave de API e remova-as", warnOnly: $testing);
    }

    private function panelAssets(): void
    {
        $this->check(is_file(public_path('build/manifest.json')), 'painel compilado (public/build)', 'rode npm run build (a imagem de produção já faz)', warnOnly: true);
    }

    private function realtime(): void
    {
        $reverb = (array) config('broadcasting.connections.reverb');
        $configured = config('broadcasting.default') === 'reverb' && filled($reverb['key'] ?? null) && filled($reverb['secret'] ?? null) && filled($reverb['app_id'] ?? null);
        $this->check($configured, 'tempo real (BROADCAST_CONNECTION=reverb + REVERB_APP_*)', 'sem Reverb, execuções só aparecem ao recarregar', warnOnly: true);
        if (! $configured) {
            return;
        }
        $host = (string) ($reverb['options']['host'] ?? '');
        $port = (int) ($reverb['options']['port'] ?? 0);
        $socket = @fsockopen($host, $port, $code, $message, 2);
        $this->check($socket !== false, "Reverb acessível ($host:$port)", 'serviço reverb fora do ar ou REVERB_HOST/PORT errados', warnOnly: true);
        if (is_resource($socket)) {
            fclose($socket);
        }
    }

    /** Cada tenant ativo precisa de provedor, agente publicado e fluxo ativo para responder. */
    private function tenants(): void
    {
        $context = app(TenantContext::class);
        foreach (Tenant::query()->where('status', 'active')->orderBy('slug')->get() as $tenant) {
            $missing = $context->runAs($tenant, fn () => array_keys(array_filter([
                'provedor' => ! ProviderConnection::query()->exists(),
                'agente publicado' => ! Agent::query()->active()->whereNotNull('published_version_id')->exists(),
                'fluxo ativo' => ! Workflow::query()->where('active', true)->whereNotNull('published_version_id')->exists(),
            ])));
            $this->check($missing === [], "tenant {$tenant->slug} pronto para responder", 'falta: '.implode(', ', $missing), warnOnly: true);
            [$sends, $ready] = $context->runAs($tenant, fn () => [
                (Workflow::query()->where('active', true)->first()?->publishedVersion?->toGraph()->nodesOfType('bitrix') ?? []) !== [],
                BitrixSettings::query()->first()?->ready() === true,
            ]);
            if ($sends || $ready) {
                $this->check($sends && $ready, "tenant {$tenant->slug}: envio ao Bitrix24", $sends
                    ? 'o fluxo tem o nó, mas falta ligar em Configurações ou o ANE_BITRIX_WEBHOOK_URL: nada será enviado'
                    : 'ligado, mas o fluxo ativo não tem o nó: rode ane:workflow:import', warnOnly: true);
            }
        }
    }

    private function observability(): void
    {
        $channels = config('logging.default') === 'stack' ? (array) config('logging.channels.stack.channels') : [config('logging.default')];
        $this->check(in_array('json', $channels, true), 'logs em JSON (LOG_STACK=json)', 'canais: '.implode(', ', $channels), warnOnly: true);
        $this->check(config('logging.channels.json.level') !== 'debug', 'LOG_LEVEL acima de debug', 'debug gera volume e pode expor conteúdo', warnOnly: true);
        $this->check(filled(config('sentry.dsn')), 'Sentry (SENTRY_LARAVEL_DSN)', 'erros só nos logs', warnOnly: true);
    }
}
