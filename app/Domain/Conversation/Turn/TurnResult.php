<?php

namespace App\Domain\Conversation\Turn;

use App\Domain\Conversation\Enums\ConversationStatus;
use App\Domain\Memory\StateChange;

/**
 * O que um turno decidiu. Só é aplicado no commit atômico.
 */
final readonly class TurnResult
{
    /**
     * @param  list<OutboundMessage>  $messages
     * @param  list<array{type: string, reason?: string}>  $actions
     * @param  array<string, mixed>  $audit  interpretação, rastro da decisão, parâmetros e templates usados (vai para o turno)
     */
    public function __construct(
        public array $messages = [],
        public array $actions = [],
        public ?string $etapa = null,
        public ?ConversationStatus $status = null,
        public ?string $flowVersion = null,
        public ?StateChange $stateChange = null,
        public array $audit = [],
        /** @var list<string> análises de mídia consumidas por este turno (marcadas como aplicadas no commit) */
        public array $mediaAnalysisIds = [],
        public ?string $workflowVersionId = null,
        /** Envia a conversa ao Bitrix24 depois do commit (D-170) */
        public bool $exportToBitrix = false,
    ) {}

    public static function noReply(): self
    {
        return new self;
    }

    public function isEmpty(): bool
    {
        return $this->messages === [] && $this->actions === [];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'messages' => array_map(fn (OutboundMessage $m) => ['text' => $m->text, 'delay_ms' => $m->delayMs, ...($m->image !== null ? ['image' => $m->image] : [])], $this->messages),
            'actions' => $this->actions,
            'etapa' => $this->etapa,
            'status' => $this->status?->value,
            'flow_version' => $this->flowVersion,
        ];
    }
}
