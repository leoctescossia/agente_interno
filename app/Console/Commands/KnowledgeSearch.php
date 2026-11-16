<?php

namespace App\Console\Commands;

use App\Domain\Flow\ParameterSnapshot;
use App\Domain\Knowledge\KnowledgeRetriever;
use App\Domain\Llm\LlmCallContext;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ane:kb:search {tenant} {query} {--k=} {--threshold=}')]
#[Description('Testa a busca na base de conhecimento (mostra trechos e similaridade)')]
final class KnowledgeSearch extends Command
{
    public function handle(TenantContext $tenants, KnowledgeRetriever $retriever): int
    {
        $tenant = Tenant::query()->where('slug', (string) $this->argument('tenant'))->firstOrFail();
        $defaults = new ParameterSnapshot(config('ane.flow.core_parameters'));

        $results = $tenants->runAs($tenant, fn () => $retriever->search(
            (string) $this->argument('query'),
            (int) ($this->option('k') ?? $defaults->get('conhecimento.k')),
            (float) ($this->option('threshold') ?? 0.0),
            null,
            new LlmCallContext,
        ));

        foreach ($results as $r) {
            $this->line(sprintf('%.3f  [%s] %s', $r['similaridade'], $r['categoria'], str_replace("\n", ' ', mb_substr($r['texto'], 0, 140))));
        }

        return self::SUCCESS;
    }
}
