<?php

namespace App\Console\Commands;

use App\Domain\Flow\Exceptions\FlowCompilationFailed;
use App\Domain\Flow\FlowImporter;
use App\Domain\Flow\FlowPublisher;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ane:flow:import {tenant : slug do tenant} {file : caminho do YAML} {--publish : publica a versão importada} {--actor=cli}')]
#[Description('Importa um arquivo de fluxo como nova versão')]
final class FlowImport extends Command
{
    public function handle(TenantContext $tenants, FlowImporter $importer, FlowPublisher $publisher): int
    {
        $tenant = Tenant::query()->where('slug', (string) $this->argument('tenant'))->first();
        $file = (string) $this->argument('file');
        if ($tenant === null || ! is_file($file)) {
            $this->error($tenant === null ? 'Tenant não encontrado.' : "Arquivo não encontrado: $file");

            return self::FAILURE;
        }

        try {
            $version = $tenants->runAs($tenant, function () use ($importer, $publisher, $file) {
                $version = $importer->import((string) file_get_contents($file), (string) $this->option('actor'));

                return $this->option('publish') ? $publisher->publish($version, (string) $this->option('actor')) : $version;
            });
        } catch (FlowCompilationFailed $e) {
            foreach ($e->errors as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $this->info("Versão {$version->label()} ({$version->status}).");

        return self::SUCCESS;
    }
}
