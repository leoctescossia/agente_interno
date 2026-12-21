<?php

namespace App\Console\Commands;

use App\Domain\Tenancy\TenantContext;
use App\Domain\Webhooks\WebhookReceipts;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ane:purge-webhook-receipts')]
#[Description('Apaga o histórico de chamadas dos webhooks mais antigo que o prazo de retenção')]
final class PurgeWebhookReceipts extends Command
{
    public function handle(TenantContext $tenants, WebhookReceipts $receipts): int
    {
        $days = (int) config('ane.webhook.receipts_days');
        $count = $tenants->runAsSystem(fn () => $receipts->purge($days));
        $this->info("Histórico de webhooks: {$count} registro(s) com mais de {$days} dias apagado(s).");

        return self::SUCCESS;
    }
}
