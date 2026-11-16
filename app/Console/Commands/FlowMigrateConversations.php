<?php

namespace App\Console\Commands;

use App\Domain\Flow\FlowMigrator;
use App\Domain\Flow\Models\FlowDefinition;
use App\Domain\Flow\Models\FlowVersion;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;

#[Signature('ane:flow:migrate {tenant} {flow} {from : versão de origem} {to : versão de destino} {--map=* : etapa_antiga:etapa_nova} {--dry-run : só valida o mapeamento} {--actor=cli}')]
#[Description('Migra conversas em andamento entre versões do fluxo, com mapeamento de etapas')]
final class FlowMigrateConversations extends Command
{
    public function handle(TenantContext $tenants, FlowMigrator $migrator): int
    {
        $tenant = Tenant::query()->where('slug', (string) $this->argument('tenant'))->first();
        if ($tenant === null) {
            $this->error('Tenant não encontrado.');

            return self::FAILURE;
        }

        $map = [];
        foreach ((array) $this->option('map') as $pair) {
            [$old, $new] = array_pad(explode(':', (string) $pair, 2), 2, '');
            $map[$old] = $new;
        }

        return $tenants->runAs($tenant, function () use ($migrator, $map): int {
            $definition = FlowDefinition::query()->where('name', (string) $this->argument('flow'))->firstOrFail();
            $version = fn (string $n) => FlowVersion::query()->where('flow_definition_id', $definition->id)->where('number', (int) $n)->firstOrFail();
            $from = $version((string) $this->argument('from'));
            $to = $version((string) $this->argument('to'));

            try {
                $full = $migrator->plan($from, $to, $map);
                foreach ($full as $old => $new) {
                    $this->line("  $old → $new");
                }
                if ($this->option('dry-run')) {
                    $this->info('Mapeamento válido (dry-run, nada foi alterado).');

                    return self::SUCCESS;
                }
                $count = $migrator->migrate($from, $to, $map, (string) $this->option('actor'));
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $this->info("Conversas migradas: $count");

            return self::SUCCESS;
        });
    }
}
