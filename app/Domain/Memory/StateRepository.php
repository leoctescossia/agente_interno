<?php

namespace App\Domain\Memory;

use App\Domain\Conversation\Models\Conversation;
use App\Domain\Memory\Models\ConversationStateRecord;
use App\Domain\Memory\Models\StateEvent;

/**
 * Leitura e gravação do estado no PostgreSQL (fonte da verdade). Gravação com optimistic locking.
 */
final class StateRepository
{
    public function load(Conversation $conversation): ConversationState
    {
        $record = ConversationStateRecord::query()->where('conversation_id', $conversation->id)->first();

        if ($record === null) {
            return new ConversationState(flowVersionId: $conversation->flow_version_id);
        }

        return new ConversationState($record->core, $record->dados, $record->version, $record->flow_version_id);
    }

    /**
     * Persiste o novo estado e a auditoria. Deve rodar dentro da transação do commit.
     * Devolve false se o estado mudou desde a leitura (outro escritor, ex.: painel).
     */
    public function apply(Conversation $conversation, StateChange $change, ?string $turnId, ?string $actor = null): bool
    {
        $record = ConversationStateRecord::query()->where('conversation_id', $conversation->id)->lockForUpdate()->first();
        $currentVersion = $record->version ?? 0;

        if ($currentVersion !== $change->expectedVersion) {
            return false;
        }

        $record ??= new ConversationStateRecord(['conversation_id' => $conversation->id]);
        $record->fill([
            'flow_version_id' => $change->flowVersionId,
            'etapa' => $change->state->etapa(),
            'core' => $change->state->core,
            'dados' => $change->state->dados,
            'version' => $currentVersion + 1,
        ])->save();

        foreach ($change->mutations as $mutation) {
            StateEvent::create([
                'conversation_id' => $conversation->id,
                'turn_id' => $turnId,
                'path' => $mutation->path,
                'before' => $mutation->before,
                'after' => $mutation->after,
                'accepted' => $mutation->accepted,
                'origin' => $mutation->origin,
                'reason' => mb_substr($mutation->reason, 0, 200),
                'actor' => $actor,
            ]);
        }

        return true;
    }
}
