<?php

namespace App\Jobs;

use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Knowledge\KnowledgeBase;
use App\Domain\Knowledge\KnowledgeFileReader;
use App\Domain\Knowledge\Models\KnowledgeDocumentVersion;
use App\Domain\Llm\LlmException;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

/** Lê o arquivo de uma versão da base (D-128) e manda indexar. Fila longa: PDFs grandes levam minutos. */
final class ReadKnowledgeFileJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1500;

    public int $tries = 2;

    /** @var list<int> */
    public array $backoff = [60];

    public function __construct(public readonly string $tenantId, public readonly string $versionId)
    {
        $this->onConnection('redis-long')->onQueue('long');
    }

    public function handle(TenantContext $tenants, KnowledgeFileReader $reader, KnowledgeBase $base): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if ($tenant === null) {
            return;
        }

        $tenants->runAs($tenant, function () use ($reader, $base): void {
            $version = KnowledgeDocumentVersion::query()->with('document')->find($this->versionId);
            if ($version === null || $version->status !== KnowledgeDocumentVersion::EXTRACTING || $version->source_path === null) {
                return;
            }
            $meta = $version->source_meta ?? [];
            $model = is_string($meta['modelo_id'] ?? null) ? ProviderModel::query()->with('connection')->where('enabled', true)->find($meta['modelo_id']) : null;
            try {
                $bytes = (string) Storage::disk((string) $version->source_disk)->get($version->source_path);
                $out = $reader->read($bytes, $version->document->title, $version->document->category, $model, (bool) ($meta['mascarar'] ?? false));
                $base->fileRead($version, $out['content'], [...$meta, 'paginas' => $out['pages'], 'lidas' => $out['read'], 'metodo' => $out['method'],
                    'modelo' => $out['method'] !== KnowledgeFileReader::METHOD_TEXT ? $model?->label : null, 'custo_micros' => $out['cost']]);
            } catch (LlmException $e) {
                if ($e->retryable && $this->attempts() < $this->tries) {
                    throw $e;
                }
                $version->update(['status' => KnowledgeDocumentVersion::FAILED, 'error' => 'Leitura do arquivo: '.mb_substr($e->getMessage(), 0, 900)]);
            } catch (InvalidArgumentException $e) {
                $version->update(['status' => KnowledgeDocumentVersion::FAILED, 'error' => $e->getMessage()]);
            }
        });
    }

    public function failed(Throwable $e): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if ($tenant !== null) {
            app(TenantContext::class)->runAs($tenant, fn () => KnowledgeDocumentVersion::query()->whereKey($this->versionId)
                ->where('status', KnowledgeDocumentVersion::EXTRACTING)->update(['status' => KnowledgeDocumentVersion::FAILED, 'error' => 'Leitura do arquivo falhou: '.mb_substr($e->getMessage(), 0, 900)]));
        }
    }
}
