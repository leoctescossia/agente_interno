<?php

namespace App\Domain\Ai\Team;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Runtime\Models\Execution;
use App\Domain\Ai\Supervision\Models\SupervisionReview;
use App\Domain\Ai\Team\Models\SatisfactionSurvey;
use App\Domain\Ai\Workflows\WorkflowRepository;
use App\Domain\Conversation\Models\Message;
use App\Domain\Llm\Models\LlmCall;
use App\Domain\Memory\Models\ConversationStateRecord;
use App\Domain\Panel\Simulator;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Lê do banco, de uma vez, o que aconteceu num período; TeamFacts calcula os índices de qualquer
 * conjunto de agentes a partir disso (D-147). Reexecuções de teste, turnos descartados e conversas em
 * sombra não contam; conversas do simulador contam só se a empresa quiser.
 */
final class TeamMetrics
{
    /** Cliente que volta a falar na primeira hora (ex.: "obrigado!") ainda é o mesmo contato. */
    private const SAME_CONTACT_H = 1;

    private const RETURN_DAYS = 7;

    public function __construct(private readonly TenantContext $tenants, private readonly WorkflowRepository $workflows) {}

    public function load(Carbon $start, Carbon $end): TeamFacts
    {
        // Com milissegundos: o formato padrão das consultas corta, e o que acabou de acontecer ficaria de fora.
        $range = [self::sql($start), self::sql($end)];
        $simulator = TeamSettings::simulator($this->tenants->tenant());
        $sale = self::stages('sale');
        $lost = self::stages('lost');
        $paused = self::stages('paused');

        $turns = array_values($this->executions($simulator)
            ->whereBetween('executions.started_at', $range)
            ->whereIn('executions.status', [Execution::OK, Execution::NO_REPLY, Execution::FAILED])
            ->orderBy('executions.started_at')
            ->get(['executions.id', 'executions.conversation_id', 'executions.status', 'executions.etapa', 'executions.final_agent_key',
                'turns.first_message_at', 'turns.finished_at', 'turns.status as turn_status'])
            ->map(fn (object $r) => [
                'conversation' => (string) $r->conversation_id, 'agent' => (string) $r->final_agent_key, 'etapa' => $r->etapa !== null ? (string) $r->etapa : null, 'status' => (string) $r->status,
                'from' => Carbon::parse($r->first_message_at), 'to' => $r->finished_at !== null ? Carbon::parse($r->finished_at) : null,
                'replied' => $r->status === Execution::OK && $r->turn_status === 'committed' && $r->finished_at !== null,
            ])->all());
        $ids = array_values(array_unique(array_column($turns, 'conversation')));

        // Etapas pelas quais cada conversa passou até o fim do período (também antes dele).
        $stages = $resolved = [];
        $history = $this->executions(true)->whereIn('executions.conversation_id', $ids)->where('executions.started_at', '<=', $range[1])
            ->where('executions.status', Execution::OK)->whereNotNull('executions.etapa')
            ->groupBy('executions.conversation_id', 'executions.etapa')
            ->get(['executions.conversation_id', 'executions.etapa', DB::raw('min(executions.finished_at) as first_at'), DB::raw('max(executions.started_at) as last_at')]);
        foreach ($history as $r) {
            $stages[$r->conversation_id][$r->etapa] = Carbon::parse($r->last_at);
            $kind = in_array($r->etapa, $sale, true) ? 'venda' : (in_array($r->etapa, $lost, true) ? 'perda' : null);
            $at = Carbon::parse($r->first_at ?? $r->last_at);
            $known = $resolved[$r->conversation_id] ?? null;
            // Venda depois de uma perda (o cliente trouxe outra conta) vale como venda.
            if ($kind !== null && ($known === null || ($kind === 'venda' && $known['kind'] === 'perda'))) {
                $resolved[$r->conversation_id] = ['kind' => $kind, 'at' => $at];
            }
        }

        $surveys = SatisfactionSurvey::query()->where(fn ($q) => $q->whereBetween('asked_at', $range)->orWhereBetween('answered_at', $range))
            ->get(['agent_id', 'score', 'asked_at', 'answered_at', 'answer_turn_id', 'conversation_id']);

        return new TeamFacts(
            start: $start,
            end: $end,
            turns: $turns,
            stages: $stages,
            resolved: $resolved,
            returned: $this->returned($resolved),
            lastInbound: DB::table('conversations')->whereIn('id', $ids)->pluck('last_inbound_at', 'id')->filter()->map(fn ($v) => Carbon::parse($v))->all(),
            reviews: $this->reviews($start, $end, $simulator),
            surveys: array_values($surveys->map(fn (SatisfactionSurvey $s) => ['agent' => (string) $s->agent_id, 'score' => $s->score,
                'asked' => $s->asked_at->between($start, $end), 'answered' => $s->answered_at !== null && $s->answered_at->between($start, $end)])->all()),
            costs: LlmCall::query()->whereIn('conversation_id', $ids)->whereBetween('created_at', $range)->groupBy('conversation_id')
                ->selectRaw('conversation_id, sum(cost_micros) as total')->toBase()->pluck('total', 'conversation_id')->map(fn ($v) => (int) $v)->all(),
            lossReasons: $this->lossReasons($resolved, $start, $end),
            funnel: $this->funnelStages([...$lost, ...$paused]),
            paused: $paused,
        );
    }

    private function executions(bool $simulator): Builder
    {
        return Execution::query()->join('turns', 'turns.id', '=', 'executions.turn_id')->join('conversations', 'conversations.id', '=', 'executions.conversation_id')
            ->where('executions.dry_run', false)->where('turns.shadow', false)->where('conversations.shadow', false)
            ->when(! $simulator, fn ($q) => $q->where('conversations.conversation_key', 'not like', Simulator::ACCOUNT.':%'))
            ->toBase();
    }

    /** @return list<array{agent: string, agent_id: string|null, supervisor: string, verdict: string, score: int|null}> */
    private function reviews(Carbon $start, Carbon $end, bool $simulator): array
    {
        return array_values(SupervisionReview::query()->leftJoin('executions', 'executions.id', '=', 'supervision_reviews.execution_id')
            ->leftJoin('conversations', 'conversations.id', '=', 'supervision_reviews.conversation_id')
            ->whereBetween('supervision_reviews.created_at', [self::sql($start), self::sql($end)])->where('supervision_reviews.status', SupervisionReview::OK)
            ->whereNotNull('supervision_reviews.verdict')
            ->when(! $simulator, fn ($q) => $q->whereNull('supervision_reviews.test_chat_id')->where('conversations.conversation_key', 'not like', Simulator::ACCOUNT.':%'))
            ->toBase()->get(['executions.final_agent_key', 'supervision_reviews.test_agent_id', 'supervision_reviews.supervisor_id', 'supervision_reviews.verdict', 'supervision_reviews.score'])
            ->map(fn (object $r) => ['agent' => (string) $r->final_agent_key, 'agent_id' => $r->test_agent_id, 'supervisor' => (string) $r->supervisor_id,
                'verdict' => (string) $r->verdict, 'score' => $r->score !== null ? (int) $r->score : null])->all());
    }

    /**
     * Conversas resolvidas em que o cliente voltou a falar depois (FCR). Responder a pesquisa não conta.
     *
     * @param  array<string, array{kind: string, at: Carbon}>  $resolved
     * @return array<string, bool>
     */
    private function returned(array $resolved): array
    {
        if ($resolved === []) {
            return [];
        }
        $surveyTurns = SatisfactionSurvey::query()->whereIn('conversation_id', array_keys($resolved))->whereNotNull('answer_turn_id')->pluck('answer_turn_id')->all();
        $messages = Message::query()->whereIn('conversation_id', array_keys($resolved))->where('direction', Message::DIRECTION_IN)->where('role', 'cliente')
            ->when($surveyTurns !== [], fn ($q) => $q->where(fn ($q) => $q->whereNull('turn_id')->orWhereNotIn('turn_id', $surveyTurns)))
            ->toBase()->get(['conversation_id', 'received_at']);
        $out = [];
        foreach ($messages as $m) {
            $at = Carbon::parse($m->received_at);
            $closed = $resolved[$m->conversation_id]['at'];
            if ($at->greaterThan($closed->copy()->addHours(self::SAME_CONTACT_H)) && $at->lessThan($closed->copy()->addDays(self::RETURN_DAYS))) {
                $out[$m->conversation_id] = true;
            }
        }

        return $out;
    }

    /**
     * Motivo de cada perda do período, em categorias: o texto do motivo pode citar o cliente e fica fora dos índices.
     *
     * @param  array<string, array{kind: string, at: Carbon}>  $resolved
     * @return array<string, string> por conversa
     */
    private function lossReasons(array $resolved, Carbon $start, Carbon $end): array
    {
        $ids = array_keys(array_filter($resolved, fn (array $r) => $r['kind'] === 'perda' && $r['at']->between($start, $end)));
        // Sem o estado da conversa, a perda continua na conta: a soma dos motivos bate com o total.
        $out = array_fill_keys($ids, 'Motivo não registrado');
        foreach (ConversationStateRecord::query()->whereIn('conversation_id', $ids)->get() as $state) {
            $out[$state->conversation_id] = self::reason((string) ($state->core['motivo_etapa'] ?? ''));
        }

        return $out;
    }

    public static function reason(string $text): string
    {
        $text = mb_strtolower($text);

        return match (true) {
            preg_match('/baixa renda|tarifa social/u', $text) === 1 => 'Baixa renda (Tarifa Social)',
            preg_match('/injetada|solar|geração própria/u', $text) === 1 => 'Já tem energia injetada',
            preg_match('/mínimo|abaixo de/u', $text) === 1 => 'Conta abaixo do mínimo',
            preg_match('/recus|não quer|desist|sem interesse|não tem interesse/u', $text) === 1 => 'Cliente recusou',
            default => 'Outro motivo',
        };
    }

    /**
     * @param  list<string>  $outside  etapas que não fazem parte do caminho da venda
     * @return list<array{key: string, label: string}>
     */
    private function funnelStages(array $outside): array
    {
        $stages = $this->workflows->activeVersion()?->toGraph()->stages() ?? [];

        return array_values(array_map(fn (array $s) => ['key' => $s['key'], 'label' => $s['label']],
            array_filter($stages, fn (array $s) => ! in_array($s['key'], $outside, true))));
    }

    public static function sql(Carbon $at): string
    {
        return $at->format('Y-m-d H:i:s.vP');
    }

    /** @return list<string> */
    public static function stages(string $group): array
    {
        return array_values(array_map(strval(...), (array) config("ane.team.{$group}_stages")));
    }

    /**
     * @param  iterable<Agent>  $agents
     * @return array<string, string> id → chave
     */
    public static function keys(iterable $agents): array
    {
        $out = [];
        foreach ($agents as $agent) {
            $out[$agent->id] = $agent->key;
        }

        return $out;
    }
}
