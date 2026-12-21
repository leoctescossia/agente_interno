<?php

/**
 * Processo filho dos testes de concorrência (tests/Concurrency). Inicia o app de verdade, espera a
 * "largada" comum (ANE_BARRIER, microtime) e executa UMA operação, imprimindo o resultado em JSON.
 *
 *   php tests/Concurrency/worker.php ingest <tenant_id> <api_client_id> '<payload json>'
 *   php tests/Concurrency/worker.php turn <tenant_id> <turn_id>
 *   php tests/Concurrency/worker.php distribute <tenant_id> <conversation_id> '<ids dos atendentes do fluxo em json>'
 */

use App\Domain\Conversation\Exceptions\IdempotencyConflict;
use App\Domain\Conversation\MessageIngestor;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Turn\OutboundMessage;
use App\Domain\Conversation\Turn\TurnHandler;
use App\Domain\Conversation\Turn\TurnOrchestrator;
use App\Domain\Conversation\Turn\TurnResult;
use App\Domain\Tenancy\Models\ApiClient;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Webhooks\ConversationDistributor;
use Illuminate\Contracts\Console\Kernel;
use Tests\Support\ScriptedTurnHandler;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $mode, $tenantId] = $argv;
$tenants = $app->make(TenantContext::class);
$tenant = Tenant::query()->findOrFail($tenantId);

$barrier = (float) getenv('ANE_BARRIER');
while (microtime(true) < $barrier) {
    usleep(100);
}

try {
    $result = $tenants->runAs($tenant, function () use ($mode, $argv, $app) {
        if ($mode === 'ingest') {
            $client = ApiClient::query()->findOrFail($argv[3]);
            $ingested = $app->make(MessageIngestor::class)->ingest($client, json_decode($argv[4], true));

            return ['ok' => true, 'message_id' => $ingested->message->id, 'created' => $ingested->created, 'seq' => $ingested->message->seq];
        }

        if ($mode === 'distribute') {
            $chosen = $app->make(ConversationDistributor::class)->agentFor(Conversation::query()->findOrFail($argv[3]), json_decode($argv[4], true));

            return ['ok' => true, 'agent' => $chosen['agent'] ?? null];
        }

        // Turno: handler roteirizado (sem LLM) que demora um pouco, para as execuções se sobreporem.
        $app->instance(TurnHandler::class, new ScriptedTurnHandler([function () {
            usleep(300_000);

            return new TurnResult([new OutboundMessage('resposta', 0)], etapa: 'x');
        }]));
        $retry = $app->make(TurnOrchestrator::class)->run($argv[3]);

        return ['ok' => true, 'retry' => $retry];
    });
} catch (IdempotencyConflict $e) {
    $result = ['ok' => false, 'error' => 'idempotency_conflict'];
} catch (Throwable $e) {
    $result = ['ok' => false, 'error' => $e::class.': '.$e->getMessage()];
}

echo json_encode($result);
