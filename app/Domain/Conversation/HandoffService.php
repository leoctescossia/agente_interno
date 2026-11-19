<?php

namespace App\Domain\Conversation;

use App\Domain\Conversation\Enums\ConversationStatus;
use App\Domain\Conversation\Enums\MessageStatus;
use App\Domain\Conversation\Enums\TurnStatus;
use App\Domain\Conversation\Exceptions\InvalidConversationTransition;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\HumanHandoff;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Conversation\Turn\TurnScheduler;
use App\Domain\Delivery\Models\Delivery;
use App\Domain\Delivery\OutboxWriter;
use Illuminate\Support\Facades\DB;

/**
 * Transferência para humano e retomada. Com status "humano" o bot não responde até o resume.
 *
 * Mudança feita pelo painel avisa o chamador com o evento `conversation.status_changed` (outbox, na
 * mesma transação). Pela API não há evento: quem chamou já sabe (D-32).
 */
final class HandoffService
{
    public function __construct(
        private readonly TurnScheduler $scheduler,
        private readonly OutboxWriter $outbox,
    ) {}

    public const SOURCE_PANEL = 'painel';

    public function handoff(Conversation $conversation, ?string $reason, ?string $agent, string $source): Conversation
    {
        return DB::transaction(function () use ($conversation, $reason, $agent, $source) {
            $conversation = $conversation->lockForUpdateFresh();

            if ($conversation->status === ConversationStatus::Encerrada) {
                throw new InvalidConversationTransition('Conversa encerrada não pode ser transferida.');
            }

            if ($conversation->status !== ConversationStatus::Humano) {
                $previous = $conversation->status;
                $this->startLocked($conversation, $reason, $source, null, $agent);
                $this->notifyCaller($conversation, $previous, $source, $reason);
            }

            return $conversation;
        });
    }

    /**
     * Inicia o handoff com a conversa já travada. Turno aberto é descartado (o bot silencia);
     * turno em execução é descartado no próprio commit.
     */
    public function startLocked(Conversation $conversation, ?string $reason, string $source, ?Turn $turn = null, ?string $agent = null): void
    {
        HumanHandoff::create([
            'conversation_id' => $conversation->id,
            'turn_id' => $turn?->id,
            'reason' => $reason,
            'source' => $source,
            'agent' => $agent,
            'start_seq' => $conversation->last_seq,
            'started_at' => now(),
        ]);

        $conversation->status = ConversationStatus::Humano;
        $conversation->save();

        $open = Turn::query()->where('conversation_id', $conversation->id)
            ->where('status', TurnStatus::Collecting)->lockForUpdate()->first();
        if ($open !== null) {
            $open->update(['status' => TurnStatus::Discarded, 'finished_at' => now()]);
            Message::query()->where('turn_id', $open->id)->update(['status' => MessageStatus::NoReply]);
        }
    }

    public function resume(Conversation $conversation, bool $replyNow, ?string $reason, string $source): Conversation
    {
        $turnToSchedule = null;

        $conversation = DB::transaction(function () use ($conversation, $replyNow, $reason, $source, &$turnToSchedule) {
            $conversation = $conversation->lockForUpdateFresh();

            if ($conversation->status === ConversationStatus::Encerrada) {
                throw new InvalidConversationTransition('Conversa encerrada não pode ser retomada.');
            }

            if ($conversation->status !== ConversationStatus::Humano) {
                return $conversation; // idempotente
            }

            $handoff = HumanHandoff::query()->where('conversation_id', $conversation->id)
                ->whereNull('resumed_at')->latest('started_at')->first();
            $handoff?->update(['resumed_at' => now(), 'resumed_source' => $source, 'resume_reason' => $reason]);

            $conversation->status = ConversationStatus::EmAndamento;
            $conversation->save();
            $this->notifyCaller($conversation, ConversationStatus::Humano, $source, $reason);

            if ($replyNow) {
                $turnToSchedule = $this->turnForPendingMessages($conversation, $handoff->start_seq ?? 0);
            }

            return $conversation;
        });

        if ($turnToSchedule !== null) {
            $this->scheduler->dispatch($turnToSchedule);
        }

        return $conversation;
    }

    private function notifyCaller(Conversation $conversation, ConversationStatus $previous, string $source, ?string $reason): void
    {
        if ($source !== self::SOURCE_PANEL) {
            return;
        }

        $this->outbox->write($conversation, Delivery::EVENT_STATUS_CHANGED, [
            'status' => $conversation->status->value,
            'previous_status' => $previous->value,
            'source' => $source,
            'reason' => $reason,
        ], null, $conversation->shadow);
    }

    /** Abre um turno imediato com as mensagens do cliente recebidas durante o handoff. */
    private function turnForPendingMessages(Conversation $conversation, int $startSeq): ?Turn
    {
        $pending = Message::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', Message::DIRECTION_IN)
            ->where('role', 'cliente')
            ->where('seq', '>', $startSeq)
            ->where('status', MessageStatus::NoReply)
            ->orderBy('seq')
            ->get();

        if ($pending->isEmpty()) {
            return null;
        }

        /** @var Message $first */
        $first = $pending->first();
        /** @var Message $last */
        $last = $pending->last();

        $turn = Turn::create([
            'conversation_id' => $conversation->id,
            'status' => TurnStatus::Collecting,
            'input_from_seq' => $first->seq,
            'input_to_seq' => $last->seq,
            'first_message_at' => $first->received_at,
            'last_message_at' => $last->received_at,
            'debounce_deadline' => now(),
            'shadow' => $pending->contains(fn (Message $m) => $m->shadow),
        ]);

        Message::query()->whereIn('id', $pending->pluck('id'))
            ->update(['turn_id' => $turn->id, 'status' => MessageStatus::Queued]);

        return $turn;
    }
}
