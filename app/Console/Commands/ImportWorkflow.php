<?php

namespace App\Console\Commands;

use App\Domain\Ai\Workflows\WorkflowFile;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Passo do deploy (D-172). Pode rodar em todo deploy: sem mudança no arquivo, não faz nada. */
#[Signature('ane:workflow:import {tenant : slug da empresa} {arquivo : ex.: flows/analise-de-arquivos.json} {--ligar-bitrix : liga o envio ao Bitrix24} {--forcar : troca mesmo que o fluxo tenha sido alterado neste servidor} {--simular : só mostra o que faria}')]
#[Description('Publica nesta empresa um fluxo que veio com o código')]
final class ImportWorkflow extends Command
{
    public function handle(TenantContext $tenants, WorkflowFile $files): int
    {
        $tenant = Tenant::query()->where('slug', $this->argument('tenant'))->first();
        if ($tenant === null) {
            $this->error("Empresa `{$this->argument('tenant')}` não encontrada. Existentes: ".Tenant::query()->orderBy('slug')->pluck('slug')->implode(', '));

            return self::FAILURE;
        }
        try {
            $file = WorkflowFile::read(base_path((string) $this->argument('arquivo')));
            $done = $tenants->runAs($tenant, fn () => $files->install($file, (bool) $this->option('ligar-bitrix'), (bool) $this->option('forcar'), (bool) $this->option('simular')));
        } catch (RuntimeException|ValidationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        foreach ($done as $line) {
            $this->line($line);
        }

        return self::SUCCESS;
    }
}
