<?php

namespace App\Domain\Ai\Team;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Team\Models\SatisfactionSurvey;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Turn;

/**
 * Pesquisa de satisfação (CSAT) no fim do atendimento (D-146): uma pergunta, nota de 1 a 5, uma vez por
 * conversa. A pergunta e a nota só são gravadas no commit do turno, junto com a resposta.
 */
final class Satisfaction
{
    public const QUESTION = "Para terminar: de 1 a 5, que nota você dá para este atendimento? ⭐\n(1 = muito ruim, 5 = excelente)";

    /** Depois disso, um número solto na conversa não é mais a nota. */
    private const VALID_H = 48;

    public function pending(Conversation $conversation): ?SatisfactionSurvey
    {
        return SatisfactionSurvey::query()->where('conversation_id', $conversation->id)->whereNull('answered_at')
            ->where('asked_at', '>=', now()->subHours(self::VALID_H))->latest('asked_at')->first();
    }

    public function alreadyAsked(Conversation $conversation): bool
    {
        return SatisfactionSurvey::query()->where('conversation_id', $conversation->id)->exists();
    }

    /**
     * Nota no começo da mensagem. `only`: a mensagem é só a nota (não precisa do agente para responder).
     *
     * @return array{score: int, only: bool}|null
     */
    public static function parse(string $text): ?array
    {
        $text = trim($text);
        if (preg_match('/^(?:⭐\x{FE0F}?\s*){1,5}$/u', $text) === 1) {
            return ['score' => min(5, mb_substr_count($text, '⭐')), 'only' => true];
        }
        // "5", "nota 5", "5/5", "5 estrelas", "5!", "5, adorei". Não: "5 pessoas", "50", "2 boletos", "10".
        if (preg_match('/^(?:(?:minha\s+)?nota\s*:?\s*|dou\s+)?([1-5])(?:\s*\/\s*5|\s*estrelas?)?\s*(?:⭐\x{FE0F}?\s*)*(?:$|[.!,;\-–\n]\s*(.*)$)/isu', $text, $m) !== 1) {
            return null;
        }

        return ['score' => (int) $m[1], 'only' => trim($m[2] ?? '', " \n.!,;-") === ''];
    }

    public static function thanks(int $score): string
    {
        return $score >= 4
            ? 'Obrigado pela sua nota! 😊 Se precisar de algo, é só chamar por aqui.'
            : 'Obrigado pela sinceridade, sua nota ajuda a gente a melhorar. Se quiser contar o que faltou, pode escrever por aqui.';
    }

    /**
     * Grava o que o turno decidiu. Roda dentro da transação do commit, com a conversa travada.
     *
     * @param  array{ask?: bool, agent?: string|null, answer?: array{survey: string, score: int}}|null  $decision
     */
    public function commit(Conversation $conversation, Turn $turn, ?array $decision): void
    {
        if ($decision === null || $turn->dry_run || $turn->shadow) {
            return;
        }
        if (isset($decision['answer'])) {
            SatisfactionSurvey::query()->whereKey($decision['answer']['survey'])->whereNull('answered_at')
                ->update(['score' => $decision['answer']['score'], 'answered_at' => now(), 'answer_turn_id' => $turn->id]);
        }
        if (($decision['ask'] ?? false) && ! $this->alreadyAsked($conversation)) {
            $agentId = isset($decision['agent']) ? Agent::query()->where('key', $decision['agent'])->value('id') : null;
            SatisfactionSurvey::create(['conversation_id' => $conversation->id, 'agent_id' => $agentId, 'asked_turn_id' => $turn->id, 'asked_at' => now()]);
        }
    }
}
