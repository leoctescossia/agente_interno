<?php

namespace App\Domain\Panel;

use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Llm\Models\LlmCall;
use App\Domain\Media\Models\MediaAnalysis;
use Illuminate\Support\Facades\DB;

/**
 * Custo de uma conversa e de cada resposta (D-154), somado das chamadas aos modelos (`llm_calls`) na hora
 * da consulta, porque a supervisão pode terminar depois do turno. A leitura dos arquivos não tem turno:
 * entra no turno da mensagem que trouxe o arquivo. Uma resposta = um turno, mesmo com mais de uma mensagem.
 */
final class ConversationCosts
{
    private const PARTS = ['agente' => 'agente', 'supervisao' => 'supervisao', 'media' => 'arquivos'];

    /**
     * @return array<string, int|array<string, array<string, int>>> total, agente, supervisao, arquivos, outros, semPreco e byMessage
     */
    public static function of(string $conversationId): array
    {
        $calls = LlmCall::query()->where('conversation_id', $conversationId)->get(['turn_id', 'media_analysis_id', 'slot', 'status', 'cost_micros']);
        $attachments = MediaAnalysis::query()->whereIn('id', $calls->pluck('media_analysis_id')->filter()->unique())->pluck('attachment_id', 'id');
        $messages = MessageAttachment::query()->whereIn('id', $attachments->unique())->pluck('message_id', 'id');
        $turns = Message::query()->whereIn('id', $messages->unique())->pluck('turn_id', 'id');

        $total = self::blank();
        $byTurn = [];
        foreach ($calls as $call) {
            $turn = $call->turn_id ?? $turns[$messages[$attachments[$call->media_analysis_id] ?? ''] ?? ''] ?? null;
            $part = self::PARTS[$call->slot] ?? 'outros';
            self::add($total, $part, $call);
            if ($turn !== null) {
                $byTurn[$turn] ??= self::blank();
                self::add($byTurn[$turn], $part, $call);
            }
        }

        // O custo aparece na última mensagem enviada do turno.
        $byMessage = [];
        $out = Message::query()->whereIn('turn_id', array_keys($byTurn))->where('direction', Message::DIRECTION_OUT)->orderBy('part')->get(['id', 'turn_id']);
        foreach ($out->groupBy('turn_id') as $turn => $sent) {
            $byMessage[(string) $sent->last()?->id] = [...$byTurn[$turn], 'mensagens' => $sent->count()];
        }

        return [...$total, 'byMessage' => $byMessage];
    }

    /**
     * Totais atuais de várias conversas (lista).
     *
     * @param  list<string>  $conversationIds
     * @return array<string, int>
     */
    public static function totals(array $conversationIds): array
    {
        return LlmCall::query()->whereIn('conversation_id', $conversationIds)->groupBy('conversation_id')
            ->select('conversation_id', DB::raw('sum(coalesce(cost_micros, 0)) as total'))->pluck('total', 'conversation_id')
            ->map(fn ($v) => (int) $v)->all();
    }

    /** @return array<string, int> */
    private static function blank(): array
    {
        return ['total' => 0, 'agente' => 0, 'supervisao' => 0, 'arquivos' => 0, 'outros' => 0, 'semPreco' => 0];
    }

    /** @param array<string, int> $sum */
    private static function add(array &$sum, string $part, LlmCall $call): void
    {
        $sum['total'] += (int) $call->cost_micros;
        $sum[$part] += (int) $call->cost_micros;
        if ($call->cost_micros === null && $call->status === 'ok') {
            $sum['semPreco']++;
        }
    }
}
