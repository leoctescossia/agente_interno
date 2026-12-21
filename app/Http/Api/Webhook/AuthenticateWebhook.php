<?php

namespace App\Http\Api\Webhook;

use App\Domain\Ai\Team\TeamRoster;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Webhooks\Models\TeamWebhook;
use App\Domain\Webhooks\Models\WebhookReceipt;
use App\Domain\Webhooks\TeamWebhooks;
use App\Domain\Webhooks\WebhookReceipts;
use App\Http\Api\Problem;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** O segredo do endereço identifica a equipe (D-157). O chat só tem um campo de URL, sem cabeçalhos. */
final class AuthenticateWebhook
{
    public function __construct(private readonly TeamWebhooks $webhooks, private readonly TenantContext $tenants, private readonly TeamRoster $roster, private readonly WebhookReceipts $receipts) {}

    public function handle(Request $request, Closure $next): Response
    {
        $webhook = $this->webhooks->findByToken((string) $request->route('token'));
        if ($webhook === null || ! $webhook->tenant->isActive() || $webhook->apiClient->isRevoked()) {
            throw Problem::notFound('Webhook');
        }

        $this->tenants->set($webhook->tenant);
        // Guarda a chamada antes de qualquer validação: o histórico mostra tudo que chegou neste endereço.
        $this->record($webhook, $request);
        if (! $webhook->enabled || $this->roster->find($webhook->supervisor_id) === null) {
            throw new Problem(403, 'webhook_disabled', 'O webhook desta equipe está desligado.');
        }
        if (! $webhook->hasUsableWorkflow()) {
            throw new Problem(503, 'webhook_without_flow', 'A equipe está sem fluxo publicado para atender.');
        }

        $request->attributes->set('webhook', $webhook);
        $request->attributes->set('api_client', $webhook->apiClient);
        Context::add(['tenant_id' => $webhook->tenant_id, 'api_client_id' => $webhook->api_client_id]);

        return $next($request);
    }

    private function record(TeamWebhook $webhook, Request $request): void
    {
        try {
            $request->attributes->set('webhook_receipt', $this->receipts->open($webhook, $request));
        } catch (Throwable $e) {
            report($e); // o histórico nunca derruba o atendimento
        }
    }

    public function terminate(Request $request, Response $response): void
    {
        $receipt = $request->attributes->get('webhook_receipt');
        if ($receipt instanceof WebhookReceipt) {
            try {
                $this->receipts->close($receipt, $response);
            } catch (Throwable $e) {
                report($e);
            }
        }
        $this->tenants->clear();
    }
}
