<?php

namespace App\Console\Commands;

use App\Domain\Knowledge\KnowledgeBase;
use App\Domain\Knowledge\Models\KnowledgeDocumentVersion;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;

#[Signature('ane:kb:approve {tenant} {version : id da versão} {--retire : aposenta em vez de aprovar} {--actor=cli}')]
#[Description('Aprova (ou aposenta) uma versão de documento da base de conhecimento')]
final class KnowledgeApprove extends Command
{
    public function handle(TenantContext $tenants, KnowledgeBase $kb): int
    {
        $tenant = Tenant::query()->where('slug', (string) $this->argument('tenant'))->first();
        if ($tenant === null) {
            $this->error('Tenant não encontrado.');

            return self::FAILURE;
        }

        return $tenants->runAs($tenant, function () use ($kb): int {
            $version = KnowledgeDocumentVersion::query()->find((string) $this->argument('version'));
            if ($version === null) {
                $this->error('Versão não encontrada.');

                return self::FAILURE;
            }
            try {
                $this->option('retire') ? $kb->retire($version) : $kb->approve($version, (string) $this->option('actor'));
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
            $this->info("Versão {$version->id}: {$version->fresh()?->status}");

            return self::SUCCESS;
        });
    }
}
