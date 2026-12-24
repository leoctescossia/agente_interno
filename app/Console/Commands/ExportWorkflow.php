<?php

namespace App\Console\Commands;

use App\Domain\Ai\Workflows\Models\Workflow;
use App\Domain\Ai\Workflows\WorkflowFile;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

#[Signature('ane:workflow:export {tenant : slug da empresa} {fluxo : nome do fluxo} {arquivo : ex.: flows/analise-de-arquivos.json}')]
#[Description('Grava o rascunho de um fluxo num arquivo do projeto, para ir a outro servidor com o código')]
final class ExportWorkflow extends Command
{
    public function handle(TenantContext $tenants, WorkflowFile $files): int
    {
        try {
            $data = $tenants->runAs(Tenant::query()->where('slug', $this->argument('tenant'))->firstOrFail(), function () use ($files): array {
                $workflow = Workflow::query()->whereNull('archived_at')->where('name', $this->argument('fluxo'))->sole();
                $files->exportImages($workflow);

                return $files->export($workflow);
            });
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $path = base_path((string) $this->argument('arquivo'));
        if (file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n") === false) {
            $this->error("Não consegui gravar $path.");

            return self::FAILURE;
        }
        $this->info("Fluxo gravado em {$this->argument('arquivo')}.");

        return self::SUCCESS;
    }
}
