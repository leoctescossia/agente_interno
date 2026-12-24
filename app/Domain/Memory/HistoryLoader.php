<?php

namespace App\Domain\Memory;

use App\Domain\Ai\Workflows\FlowImages;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\Turn;
use Carbon\CarbonInterface;

/**
 * Histórico conversacional para o modelo: as últimas N INTERAÇÕES (bloco de mensagens do cliente
 * + resposta da Ane), lidas do PostgreSQL, em ordem cronológica. Exclui as mensagens do turno atual
 * (e, no dry-run, tudo o que veio depois do turno original).
 */
final class HistoryLoader
{
    /**
     * @param  CarbonInterface|null  $since  limite da memória dos agentes (MemoryWindow)
     * @return list<array{papel: string, texto: string, seq: int|null, em: string}>
     */
    public function forTurn(Turn $turn, int $interactions, ?CarbonInterface $since = null): array
    {
        $rows = Message::query()
            ->where('conversation_id', $turn->conversation_id)
            ->where(fn ($q) => $q->where('direction', Message::DIRECTION_OUT)->orWhere('seq', '<', $turn->input_from_seq))
            ->where(fn ($q) => $q->whereNull('turn_id')->orWhere('turn_id', '!=', $turn->id))
            // Dry-run de um turno antigo: só o que existia quando o turno original começou.
            ->when($turn->dry_run, fn ($q) => $q->where('created_at', '<', $turn->first_message_at))
            ->when($since !== null, fn ($q) => $q->where('created_at', '>=', $since))
            ->orderByDesc('created_at')->orderByDesc('seq')->orderByDesc('part')
            ->limit(max(1, $interactions) * 12)
            ->get();

        // Agrupa do mais recente para o mais antigo: uma interação começa num bloco de mensagens do cliente.
        $selected = [];
        $count = 0;
        $previousWasInbound = false;
        foreach ($rows as $message) {
            $inbound = $message->direction === Message::DIRECTION_IN;
            if (! $inbound && $previousWasInbound) {
                $count++; // passou de um bloco do cliente para uma resposta anterior: interação fechada
                if ($count >= $interactions) {
                    break;
                }
            }
            $selected[] = $message;
            $previousWasInbound = $inbound;
        }

        return array_map(fn (Message $m) => [
            'papel' => $m->direction === Message::DIRECTION_OUT ? 'ane' : $m->role,
            'texto' => FlowImages::describe((string) $m->content),
            'seq' => $m->seq,
            'em' => $m->created_at->toIso8601String(),
        ], array_reverse($selected));
    }

    /** A conversa tem mensagens que ficaram fora da memória pelo limite de dias. */
    public function hasOlder(Turn $turn, CarbonInterface $since): bool
    {
        return Message::query()->where('conversation_id', $turn->conversation_id)->where('created_at', '<', $since)->exists();
    }
}
