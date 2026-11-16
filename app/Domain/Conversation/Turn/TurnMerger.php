<?php

namespace App\Domain\Conversation\Turn;

use App\Domain\Conversation\Enums\MessageStatus;
use App\Domain\Conversation\Enums\TurnStatus;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\Turn;
use Illuminate\Support\Carbon;

/**
 * Devolve as mensagens de um turno interrompido (substituído ou com falha) para o turno aberto
 * da conversa, para que sejam reprocessadas JUNTO com as mensagens novas.
 *
 * Deve rodar dentro de uma transação com a conversa travada (FOR UPDATE).
 */
final class TurnMerger
{
    /**
     * @return Turn o turno aberto (collecting) que agora contém as mensagens
     */
    public function reopen(Conversation $conversation, Turn $turn, ?Carbon $notBefore, bool $countAsSupersede): Turn
    {
        $open = $this->openTurn($conversation);
        $supersedeCount = $turn->supersede_count + ($countAsSupersede ? 1 : 0);

        if ($open === null || $open->id === $turn->id) {
            $turn->status = TurnStatus::Collecting;
            $turn->supersede_count = $supersedeCount;
            $turn->not_before = $notBefore;
            $turn->save();
            $this->markQueued($turn->id);

            return $turn;
        }

        $open->input_from_seq = min($open->input_from_seq, $turn->input_from_seq);
        if ($turn->first_message_at->lessThan($open->first_message_at)) {
            $open->first_message_at = $turn->first_message_at;
        }
        $open->supersede_count = max($open->supersede_count, $supersedeCount);
        $open->failures = max($open->failures, $turn->failures);
        if ($notBefore !== null && ($open->not_before === null || $notBefore->greaterThan($open->not_before))) {
            $open->not_before = $notBefore;
        }
        $open->shadow = $open->shadow || $turn->shadow;
        $open->save();

        Message::query()->where('turn_id', $turn->id)->update(['turn_id' => $open->id]);
        $this->markQueued($open->id);

        $turn->status = TurnStatus::Superseded;
        $turn->superseded_by = $open->id;
        $turn->finished_at = now();
        $turn->save();

        return $open;
    }

    public function openTurn(Conversation $conversation): ?Turn
    {
        /** @var Turn|null */
        return Turn::query()
            ->where('conversation_id', $conversation->id)
            ->where('status', TurnStatus::Collecting)
            ->lockForUpdate()
            ->first();
    }

    private function markQueued(string $turnId): void
    {
        Message::query()->where('turn_id', $turnId)->where('direction', Message::DIRECTION_IN)
            ->update(['status' => MessageStatus::Queued]);
    }
}
