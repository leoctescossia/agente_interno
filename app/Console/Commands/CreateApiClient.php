<?php

namespace App\Console\Commands;

use App\Domain\Tenancy\ApiKeys;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;

#[Signature('ane:client:create {tenant : slug do tenant} {name : nome do sistema chamador} {--callback= : URL do callback (https)} {--rate= : requisições por minuto}')]
#[Description('Emite uma chave de API (exibida uma única vez)')]
final class CreateApiClient extends Command
{
    public function handle(ApiKeys $keys): int
    {
        $tenant = Tenant::query()->where('slug', (string) $this->argument('tenant'))->first();
        if ($tenant === null) {
            $this->error('Tenant não encontrado.');

            return self::FAILURE;
        }

        try {
            $issued = $keys->issue(
                $tenant,
                (string) $this->argument('name'),
                $this->option('callback') !== null ? (string) $this->option('callback') : null,
                $this->option('rate') !== null ? (int) $this->option('rate') : null,
            );
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Cliente criado: '.$issued['client']->id);
        $this->line('Chave de API (guarde agora, não será exibida de novo):');
        $this->line('  '.$issued['key']);
        if ($issued['callback_secret'] !== null) {
            $this->line('Segredo do callback (verificação HMAC):');
            $this->line('  '.$issued['callback_secret']);
        }

        return self::SUCCESS;
    }
}
