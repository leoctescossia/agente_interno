<?php

namespace App\Jobs;

use App\Domain\Ai\Agents\Models\AgentTestChat;
use App\Domain\Ai\Management\ManagementTriggers;
use App\Domain\Ai\Supervision\Supervisor;
use App\Domain\Ai\Supervision\TestSupervision;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Supervisão de uma resposta da aba Conversa do agente (modo local, D-127): cada supervisor que
 * supervisiona o agente revisa, sem amostragem, e o gerente é acionado como num turno real.
 */
final class SuperviseTestChatJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 1;

    public function __construct(public readonly string $tenantId, public readonly string $chatId, public readonly string $messageId)
    {
        $this->onConnection('redis-long')->onQueue('long');
    }

    public function handle(TenantContext $tenants, Supervisor $supervisor, ManagementTriggers $triggers): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if ($tenant === null || ! TestSupervision::enabled($tenant)) {
            return;
        }
        Context::add(['tenant_id' => $tenant->id, 'test_chat_id' => $this->chatId]);

        $tenants->runAs($tenant, function () use ($supervisor, $triggers): void {
            $chat = AgentTestChat::query()->find($this->chatId);
            if ($chat === null) {
                return;
            }
            foreach (SuperviseTurnJob::supervisorsOf([$chat->agent_id], sample: false) as $agent) {
                try {
                    $review = $supervisor->reviewTestChat($agent, $chat, $this->messageId);
                    if ($review !== null) {
                        $triggers->afterReview($review);
                    }
                } catch (Throwable $e) {
                    Log::warning('supervisao.teste.falhou', ['supervisor' => $agent->key, 'erro' => $e->getMessage()]);
                }
            }
        });
    }
}
