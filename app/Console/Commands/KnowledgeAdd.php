<?php

namespace App\Console\Commands;

use App\Domain\Knowledge\KnowledgeBase;
use App\Domain\Knowledge\KnowledgeIndexer;
use App\Domain\Knowledge\Models\KnowledgeDocument;
use App\Domain\Knowledge\Models\KnowledgeDocumentVersion;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;

#[Signature('ane:kb:add {tenant} {file : texto ou markdown} {--title=} {--category=faq} {--document= : id do documento (nova versão)} {--sync : indexa agora, sem fila} {--approve : aprova depois de indexar} {--actor=cli}')]
#[Description('Cadastra (ou versiona) um documento da base de conhecimento')]
final class KnowledgeAdd extends Command
{
    public function handle(TenantContext $tenants, KnowledgeBase $kb, KnowledgeIndexer $indexer): int
    {
        $tenant = Tenant::query()->where('slug', (string) $this->argument('tenant'))->first();
        $file = (string) $this->argument('file');
        if ($tenant === null || ! is_file($file)) {
            $this->error($tenant === null ? 'Tenant não encontrado.' : "Arquivo não encontrado: $file");

            return self::FAILURE;
        }

        return $tenants->runAs($tenant, function () use ($kb, $indexer, $file): int {
            $document = $this->option('document') !== null ? KnowledgeDocument::query()->find((string) $this->option('document')) : null;
            try {
                $version = $kb->addVersion((string) ($this->option('title') ?? basename($file)), (string) $this->option('category'), (string) file_get_contents($file), (string) $this->option('actor'), $document);
                if ($this->option('sync') && $version->status === KnowledgeDocumentVersion::INDEXING) {
                    $indexer->index($version);
                    $version->refresh();
                }
                if ($this->option('approve')) {
                    $version = $kb->approve($version, (string) $this->option('actor'));
                }
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $this->info("Documento {$version->document_id} v{$version->version}: {$version->status} ({$version->chunk_count} trechos). Versão: {$version->id}");

            return self::SUCCESS;
        });
    }
}
