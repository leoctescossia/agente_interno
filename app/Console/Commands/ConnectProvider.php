<?php

namespace App\Console\Commands;

use App\Domain\Ai\Providers\ModelCatalog;
use App\Domain\Ai\Providers\Models\ProviderConnection;
use App\Domain\Ai\Providers\ProviderType;
use App\Domain\Llm\LlmException;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Liga um tenant a um provedor usando a chave do .env do servidor (OPENAI_API_KEY, ANTHROPIC_API_KEY,
 * OPENROUTER_API_KEY). A chave não é copiada para o banco: trocar no .env vale na hora. Idempotente:
 * rodar de novo só sincroniza o catálogo.
 */
#[Signature('ane:provider:connect {tenant : slug do tenant} {type : openai, anthropic, openrouter ou claude_code} {--name= : nome da conexão (padrão: nome do provedor)}')]
#[Description('Conecta um provedor de modelos com a chave do .env do servidor e sincroniza o catálogo')]
final class ConnectProvider extends Command
{
    public function handle(TenantContext $context, ModelCatalog $catalog): int
    {
        $tenant = Tenant::query()->where('slug', (string) $this->argument('tenant'))->first();
        if ($tenant === null) {
            $this->error('Tenant não encontrado.');

            return self::FAILURE;
        }
        $type = ProviderType::tryFrom((string) $this->argument('type'));
        if ($type === null || ($type->serverKeyEnv() === null && ! $type->isLocalCli())) {
            $this->error('Tipo inválido: use openai, anthropic, openrouter ou claude_code.');

            return self::FAILURE;
        }
        if (! $type->isAvailable()) {
            $this->error('Claude Code (plano pessoal) está desligado: defina ANE_CLAUDE_CODE_ENABLED=true no .env (em produção, para teste, também ANE_CLAUDE_CODE_ALLOW_PRODUCTION=true).');

            return self::FAILURE;
        }
        if (! $type->isLocalCli() && $type->serverKey() === null) {
            $this->error("Defina {$type->serverKeyEnv()} no .env do servidor (e rode php artisan config:clear se a configuração estiver em cache).");

            return self::FAILURE;
        }

        return $context->runAs($tenant, function () use ($type, $catalog): int {
            $name = (string) ($this->option('name') ?? $type->label());
            $connection = ProviderConnection::query()->where('name', $name)->first();
            if ($connection !== null && $connection->type !== $type) {
                $this->error("Já existe a conexão \"$name\" de outro tipo ({$connection->type->label()}). Use --name.");

                return self::FAILURE;
            }
            $connection ??= new ProviderConnection(['name' => $name, 'type' => $type]);
            $settings = $connection->settings ?? [];
            if (! $type->isLocalCli()) {
                $settings['key_source'] = ProviderConnection::KEY_FROM_SERVER;
            }
            // no Claude Code a api_key é o token do plano salvo pelo painel: rodar de novo não pode apagá-lo
            $connection->forceFill(['api_key' => $type->isLocalCli() ? $connection->api_key : null, 'base_url' => null, 'settings' => $settings])->save();

            try {
                $result = $catalog->sync($connection);
            } catch (LlmException $e) {
                $this->error('Conexão salva, mas o provedor recusou: '.$e->getMessage());

                return self::FAILURE;
            }

            $source = $type->isLocalCli() ? 'o login do plano no Claude Code desta máquina' : "{$type->serverKeyEnv()} do .env";
            $this->info("Conexão \"$name\" usando $source. Modelos: {$result['added']} novos, {$result['updated']} atualizados.");
            $this->line('Habilite no painel (Provedores e modelos) os modelos que os agentes podem usar.');

            return self::SUCCESS;
        });
    }
}
