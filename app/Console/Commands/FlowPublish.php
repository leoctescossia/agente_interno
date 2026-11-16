<?php

namespace App\Console\Commands;

use App\Domain\Flow\Exceptions\FlowCompilationFailed;
use App\Domain\Flow\FlowPublisher;
use App\Domain\Flow\Models\FlowDefinition;
use App\Domain\Flow\Models\FlowVersion;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ane:flow:publish {tenant} {flow : nome do fluxo} {number : número da versão} {--actor=cli}')]
#[Description('Publica uma versão do fluxo (também serve de rollback para uma versão anterior)')]
final class FlowPublish extends Command
{
    public function handle(TenantContext $tenants, FlowPublisher $publisher): int
    {
        $tenant = Tenant::query()->where('slug', (string) $this->argument('tenant'))->first();
        if ($tenant === null) {
            $this->error('Tenant não encontrado.');

            return self::FAILURE;
        }

        return $tenants->runAs($tenant, function () use ($publisher): int {
            $definition = FlowDefinition::query()->where('name', (string) $this->argument('flow'))->first();
            $version = $definition !== null
                ? FlowVersion::query()->where('flow_definition_id', $definition->id)->where('number', (int) $this->argument('number'))->first()
                : null;
            if ($version === null) {
                $this->error('Versão não encontrada.');

                return self::FAILURE;
            }

            try {
                $publisher->publish($version, (string) $this->option('actor'));
            } catch (FlowCompilationFailed $e) {
                foreach ($e->errors as $error) {
                    $this->error($error);
                }

                return self::FAILURE;
            }

            $this->info("Publicada: {$version->label()}. Conversas em andamento continuam na versão em que começaram.");

            return self::SUCCESS;
        });
    }
}
