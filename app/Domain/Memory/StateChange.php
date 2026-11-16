<?php

namespace App\Domain\Memory;

/** Novo estado + mutações a persistir no commit do turno, com a versão lida (optimistic locking). */
final readonly class StateChange
{
    /**
     * @param  list<StateMutation>  $mutations
     */
    public function __construct(
        public ConversationState $state,
        public array $mutations,
        public int $expectedVersion,
        public ?string $flowVersionId,
    ) {}
}
