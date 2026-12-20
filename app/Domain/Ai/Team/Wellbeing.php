<?php

namespace App\Domain\Ai\Team;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Management\Models\ManagementProposal;
use App\Domain\Ai\Runtime\Models\Execution;
use App\Domain\Ai\Supervision\Models\AgentFeedback;
use App\Domain\Ai\Supervision\Models\SupervisionReview;
use App\Domain\Ai\Team\Models\TeamGoal;
use App\Domain\Llm\Models\LlmCall;
use App\Domain\Panel\Simulator;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lê do banco os sinais do "bem-estar" dos agentes (D-151); WellbeingFacts calcula os níveis. São sinais de
 * operação, não sentimentos: o agente nunca é perguntado e os níveis não entram no prompt dele.
 */
final class Wellbeing
{
    /** Janela dos níveis e histórico para saber o normal de cada agente. */
    public const WINDOW_H = 24;

    private const BASELINE_DAYS = 7;

    public function __construct(private readonly TenantContext $tenants) {}

    /**
     * Níveis de agora de cada agente.
     *
     * @param  Collection<string, Agent>  $agents  por id, com a versão publicada
     * @return array<string, array<string, mixed>>
     */
    public function now(Collection $agents): array
    {
        $now = now();
        $facts = $this->load($agents, $now->copy()->subDays(self::BASELINE_DAYS), $now);

        return $agents->map(fn (Agent $a) => $facts->levels($a, $now))->all();
    }

    /**
     * Um ponto por dia (horário de Brasília), do mais antigo até hoje.
     *
     * @param  Collection<string, Agent>  $agents
     * @return array<string, list<array<string, int|string|null>>> `dia` e o valor de cada nível
     */
    public function history(Collection $agents, int $days): array
    {
        $today = now()->setTimezone((string) config('ane.team.timezone'))->startOfDay();
        $facts = $this->load($agents, $today->copy()->subDays($days)->utc(), now());
        $out = [];
        foreach ($agents as $id => $agent) {
            $out[$id] = [];
            for ($i = $days - 1; $i >= 0; $i--) {
                $day = $today->copy()->subDays($i);
                $levels = $facts->levels($agent, $day->copy()->addDay()->utc()->min(now()), $day->copy()->utc(), trend: false);
                $out[$id][] = ['dia' => $day->format('Y-m-d'), ...array_map(fn (array $l) => $l['valor'], $levels['niveis'])];
            }
        }

        return $out;
    }

    /** @param Collection<string, Agent> $agents */
    private function load(Collection $agents, Carbon $start, Carbon $end): WellbeingFacts
    {
        $range = [TeamMetrics::sql($start), TeamMetrics::sql($end)];
        $simulator = TeamSettings::simulator($this->tenants->tenant());
        $ms = fn (mixed $at) => Carbon::parse($at)->getTimestampMs();
        $keys = $agents->mapWithKeys(fn (Agent $a) => [$a->key => $a->id]);

        $purposes = $keys->keys()->flatMap(fn (string $k) => ["agente:$k", "supervisao:$k", "gestao:$k", "reuniao:$k"])->all();
        $calls = LlmCall::query()->leftJoin('conversations', 'conversations.id', '=', 'llm_calls.conversation_id')->whereIn('llm_calls.purpose', $purposes)->whereBetween('llm_calls.created_at', $range)
            ->when(! $simulator, fn ($q) => $q->where(fn ($q) => $q->whereNull('llm_calls.conversation_id')->where('llm_calls.purpose', 'not like', 'agente:%')->orWhere('conversations.conversation_key', 'not like', Simulator::ACCOUNT.':%')))
            ->orderBy('llm_calls.created_at')->toBase()->get(['llm_calls.purpose', 'llm_calls.input_tokens', 'llm_calls.latency_ms', 'llm_calls.status', 'llm_calls.created_at'])
            ->map(fn (object $c) => ['agent' => $keys[explode(':', (string) $c->purpose, 2)[1]], 'at' => $ms($c->created_at), 'tokens' => (int) $c->input_tokens, 'latency' => (int) $c->latency_ms, 'failed' => $c->status !== 'ok']);

        // Posição de cada resposta na conversa, contando também o que veio antes do período.
        $replies = DB::query()->fromSub(Execution::query()->join('conversations', 'conversations.id', '=', 'executions.conversation_id')
            ->where('executions.dry_run', false)->where('conversations.shadow', false)->whereIn('executions.status', [Execution::OK, Execution::FAILED])
            ->when(! $simulator, fn ($q) => $q->where('conversations.conversation_key', 'not like', Simulator::ACCOUNT.':%'))
            ->select(['executions.final_agent_key', 'executions.conversation_id', 'executions.started_at', 'executions.finished_at'])
            ->selectRaw('row_number() over (partition by executions.conversation_id order by executions.started_at) as position')->toBase(), 'r')
            ->whereBetween('started_at', $range)->whereIn('final_agent_key', $keys->keys())->orderBy('started_at')->get()
            ->map(fn (object $r) => ['agent' => $keys[$r->final_agent_key], 'at' => $ms($r->started_at), 'end' => $ms($r->finished_at ?? $r->started_at), 'conversation' => (string) $r->conversation_id, 'position' => (int) $r->position]);

        $reviews = SupervisionReview::query()->leftJoin('executions', 'executions.id', '=', 'supervision_reviews.execution_id')->leftJoin('conversations', 'conversations.id', '=', 'supervision_reviews.conversation_id')
            ->where('supervision_reviews.status', SupervisionReview::OK)->whereBetween('supervision_reviews.created_at', $range)
            ->when(! $simulator, fn ($q) => $q->whereNull('supervision_reviews.test_chat_id')->where('conversations.conversation_key', 'not like', Simulator::ACCOUNT.':%'))
            ->get(['supervision_reviews.*', 'executions.final_agent_key'])
            ->map(function (SupervisionReview $r) use ($keys, $ms): array {
                $agent = $r->test_agent_id ?? $keys[(string) $r->getAttribute('final_agent_key')] ?? null;

                return ['agent' => $agent, 'at' => $ms($r->created_at), 'score' => $r->score, 'replaced' => in_array($r->correction_status, [SupervisionReview::CORRECTION_REPLACED, SupervisionReview::CORRECTION_SENT], true),
                    'classified' => $r->error_types !== null, 'types' => $agent !== null ? $r->deliriumOf($agent) : []];
            })->filter(fn (array $r) => $r['agent'] !== null);

        $feedbacks = AgentFeedback::query()->whereIn('agent_id', $agents->keys())->whereIn('kind', ['elogio', 'bronca'])->whereBetween('created_at', $range)->get(['agent_id', 'kind', 'created_at'])
            ->map(fn (AgentFeedback $f) => ['agent' => $f->agent_id, 'at' => $ms($f->created_at), 'praise' => $f->kind === 'elogio']);
        $goals = TeamGoal::query()->whereIn('status', [TeamGoal::MET, TeamGoal::MISSED])->whereBetween('evaluated_at', $range)->get(['agent_id', 'status', 'evaluated_at'])
            ->map(fn (TeamGoal $g) => ['agent' => $g->agent_id, 'at' => $ms($g->evaluated_at), 'hit' => $g->status === TeamGoal::MET]);
        $proposals = ManagementProposal::query()->whereIn('status', [ManagementProposal::APPLIED, ManagementProposal::ACCEPTED, ManagementProposal::REJECTED])->whereBetween('decided_at', $range)
            ->get(['manager_id', 'status', 'decided_at'])->map(fn (ManagementProposal $p) => ['agent' => $p->manager_id, 'at' => $ms($p->decided_at), 'approved' => $p->status !== ManagementProposal::REJECTED]);

        return new WellbeingFacts(
            calls: self::byAgent($calls),
            replies: self::byAgent($replies),
            reviews: self::byAgent($reviews),
            feedbacks: self::byAgent($feedbacks),
            goals: self::byAgent($goals),
            proposals: self::byAgent($proposals),
        );
    }

    /**
     * @template T of array<string, mixed>
     *
     * @param  Collection<int, T>  $rows
     * @return array<string, list<T>>
     */
    private static function byAgent(Collection $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['agent']][] = $row;
        }

        return $out;
    }
}
