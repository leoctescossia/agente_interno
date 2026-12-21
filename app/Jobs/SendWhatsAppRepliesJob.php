<?php

namespace App\Jobs;

use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Webhooks\Models\TeamWebhook;
use App\Domain\Webhooks\WhatsAppSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Manda pela Meta a imagem do agente e as mensagens que vêm depois dela, uma a uma e na ordem, depois de o chat
 * enviar o texto que veio na resposta do webhook. Sem nova tentativa: repetir mandaria mensagem em duplicidade.
 */
final class SendWhatsAppRepliesJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    /** Pausa máxima entre duas mensagens (o `delay_ms` do fluxo, limitado). */
    private const MAX_PAUSE_MS = 4000;

    /** @param list<array<string, mixed>> $messages */
    public function __construct(
        public readonly string $tenantId,
        public readonly string $webhookId,
        public readonly string $phoneNumberId,
        public readonly string $to,
        public readonly array $messages,
    ) {
        $this->onQueue('deliveries');
    }

    public function handle(TenantContext $tenants, WhatsAppSender $sender): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if ($tenant === null) {
            return;
        }

        $tenants->runAs($tenant, function () use ($sender): void {
            $webhook = TeamWebhook::query()->find($this->webhookId);
            if ($webhook === null || ! $webhook->send_images) {
                return;
            }
            foreach ($this->messages as $i => $message) {
                if ($i > 0) {
                    usleep(max(600, min(self::MAX_PAUSE_MS, (int) ($message['delay_ms'] ?? 0))) * 1000);
                }
                // Uma recusa não derruba as demais: o cliente recebe o que for possível, e o motivo fica no log.
                $sender->send($webhook, $this->phoneNumberId, $this->to, $message);
            }
        });
    }
}
