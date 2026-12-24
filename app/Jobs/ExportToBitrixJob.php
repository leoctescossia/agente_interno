<?php

namespace App\Jobs;

use App\Domain\Bitrix\BitrixExporter;
use App\Domain\Bitrix\Models\BitrixExport;
use App\Domain\Support\ConversationLock;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Context;

/** Uma tentativa de envio ao Bitrix24. As novas tentativas são do BitrixExporter, que guarda o que já foi feito. */
final class ExportToBitrixJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Abaixo do `retry_after` da fila (200 s): a mesma tentativa nunca roda duas vezes. */
    public int $timeout = 185;

    public function __construct(public readonly string $tenantId, public readonly string $exportId)
    {
        $this->onConnection('redis')->onQueue('default');
    }

    public function handle(TenantContext $tenants, BitrixExporter $exporter, ConversationLock $locks): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if ($tenant === null) {
            return;
        }
        Context::add(['tenant_id' => $tenant->id, 'bitrix_export_id' => $this->exportId]);

        $tenants->runAs($tenant, function () use ($exporter, $locks): void {
            $held = $locks->acquire('bitrix:'.$this->exportId, $this->exportId.':'.uniqid(), $this->timeout + 10);
            if ($held === null) {
                return;
            }
            try {
                $export = BitrixExport::query()->find($this->exportId);
                if ($export !== null) {
                    $exporter->run($export);
                }
            } finally {
                $held->release();
            }
        });
    }
}
