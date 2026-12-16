<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * Evento ao vivo de uma execução (docs/AGENTES.md §9), em dois canais privados: a lista de execuções
 * do tenant e a execução aberta na tela. Enviado na hora (sem fila): quem assiste vê em tempo real.
 */
final class ExecutionUpdated implements ShouldBroadcastNow
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        public readonly string $tenantId,
        public readonly string $executionId,
        public readonly string $type,
        public readonly array $payload,
        public readonly ?int $seq,
    ) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel("tenant.{$this->tenantId}.executions"), new PrivateChannel("execution.{$this->executionId}")];
    }

    public function broadcastAs(): string
    {
        return 'execution.updated';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return ['execution_id' => $this->executionId, 'type' => $this->type, 'seq' => $this->seq, 'payload' => $this->payload];
    }
}
