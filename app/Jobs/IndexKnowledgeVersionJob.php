<?php

namespace App\Jobs;

use App\Domain\Knowledge\KnowledgeIndexer;
use App\Domain\Knowledge\Models\KnowledgeDocumentVersion;
use App\Domain\Llm\LlmException;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class IndexKnowledgeVersionJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(public readonly string $tenantId, public readonly string $versionId)
    {
        $this->onQueue((string) config('ane.knowledge.queue'));
    }

    public function handle(TenantContext $tenants, KnowledgeIndexer $indexer): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if ($tenant === null) {
            return;
        }

        $tenants->runAs($tenant, function () use ($indexer): void {
            $version = KnowledgeDocumentVersion::query()->find($this->versionId);
            if ($version === null || $version->status !== KnowledgeDocumentVersion::INDEXING) {
                return;
            }
            try {
                $indexer->index($version);
            } catch (LlmException $e) {
                if ($e->retryable && $this->attempts() < $this->tries) {
                    throw $e; // a fila tenta de novo com backoff
                }
                $version->update(['status' => KnowledgeDocumentVersion::FAILED, 'error' => mb_substr($e->getMessage(), 0, 1000)]);
            }
        });
    }
}
