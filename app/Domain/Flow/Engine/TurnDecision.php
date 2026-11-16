<?php

namespace App\Domain\Flow\Engine;

use App\Domain\Memory\ConversationState;
use App\Domain\Memory\StateMutation;

/**
 * Resultado do motor: novo estado (com o log de mutações), plano de mensagens, ações e o rastro da decisão.
 */
final readonly class TurnDecision
{
    /**
     * @param  list<StateMutation>  $mutations
     * @param  list<PlanItem>  $plan
     * @param  list<array{type: string, reason?: string}>  $actions
     * @param  list<string>  $events
     * @param  list<array<string, mixed>>  $trace
     */
    public function __construct(
        public ConversationState $state,
        public array $mutations,
        public array $plan,
        public array $actions,
        public ?string $status,
        public array $events,
        public array $trace,
    ) {}

    public function etapa(): ?string
    {
        return $this->state->etapa();
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'etapa' => $this->etapa(),
            'status' => $this->status,
            'plano' => array_map(fn (PlanItem $i) => $i->toArray(), $this->plan),
            'acoes' => $this->actions,
            'eventos' => $this->events,
            'rastro' => $this->trace,
        ];
    }
}
