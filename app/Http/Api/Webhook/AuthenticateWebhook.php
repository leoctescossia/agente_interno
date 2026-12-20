<?php

namespace App\Http\Api\Webhook;

use App\Domain\Ai\Team\TeamRoster;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Webhooks\TeamWebhooks;
use App\Http\Api\Problem;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;

/** O segredo do endereço identifica a equipe (D-157). O chat só tem um campo de URL, sem cabeçalhos. */
final class AuthenticateWebhook
{
    public function __construct(private readonly TeamWebhooks $webhooks, private readonly TenantContext $tenants, private readonly TeamRoster $roster) {}

    public function handle(Request $request, Closure $next): Response
    {
        $webhook = $this->webhooks->findByToken((string) $request->route('token'));
        if ($webhook === null || ! $webhook->tenant->isActive() || $webhook->apiClient->isRevoked()) {
            throw Problem::notFound('Webhook');
        }

        $this->tenants->set($webhook->tenant);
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

    public function terminate(Request $request, Response $response): void
    {
        $this->tenants->clear();
    }
}
