<?php

namespace App\Domain\Ai\Team;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Team\Models\TeamGoal;
use App\Domain\Ai\Team\Models\TeamMeeting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Confere as metas vencidas com os índices do período de cada uma e guarda as novas (D-148). */
final class GoalKeeper
{
    public function __construct(private readonly TeamMetrics $metrics) {}

    /** @return Collection<int, TeamGoal> metas conferidas agora */
    public function settle(Team $team, string $kind, Carbon $now): Collection
    {
        $due = TeamGoal::query()->whereIn('agent_id', $team->agents->keys())->where('status', TeamGoal::OPEN)->where('ends_at', '<=', $now)->with('agent')->orderBy('ends_at')->get()
            // A meta da semana termina à meia-noite, mas é cobrada na semanal das 6h, e não no fechamento do domingo.
            ->filter(fn (TeamGoal $g) => $kind === TeamMeeting::WEEKLY || $g->starts_at->diffInHours($g->ends_at) <= 36 || $g->ends_at->lessThan($now->copy()->subDay()))->values();
        $facts = [];
        foreach ($due as $goal) {
            $period = $goal->starts_at->getTimestamp().'-'.$goal->ends_at->getTimestamp();
            $facts[$period] ??= $this->metrics->load($goal->starts_at, $goal->ends_at);
            $this->fill($goal, $facts[$period]);
            $rule = TeamGoal::METRICS[$goal->metric];
            $goal->status = match (true) {
                $goal->result === null || $goal->sample < $rule['sample'] => TeamGoal::NO_DATA,
                $rule['up'] ? $goal->result >= $goal->target : $goal->result <= $goal->target => TeamGoal::MET,
                default => TeamGoal::MISSED,
            };
            $goal->evaluated_at = $now;
            $goal->save();
        }

        return $due;
    }

    /** @return Collection<int, TeamGoal> metas em andamento, com o resultado parcial (não gravado) */
    public function progress(Team $team, Carbon $now): Collection
    {
        $open = TeamGoal::query()->whereIn('agent_id', $team->agents->keys())->where('status', TeamGoal::OPEN)->where('ends_at', '>', $now)->with('agent')->orderBy('ends_at')->get();
        $facts = [];
        foreach ($open as $goal) {
            $facts[$goal->starts_at->getTimestamp()] ??= $this->metrics->load($goal->starts_at, $now);
            $this->fill($goal, $facts[$goal->starts_at->getTimestamp()]);
        }

        return $open;
    }

    /** @param array{indicador: string, alvo: float, motivo: string} $item */
    public function set(TeamMeeting $meeting, Agent $agent, array $item, ?float $baseline, Carbon $now, Carbon $end): TeamGoal
    {
        // Uma meta nova do mesmo índice para o mesmo prazo troca a anterior.
        TeamGoal::query()->where('agent_id', $agent->id)->where('metric', $item['indicador'])->where('status', TeamGoal::OPEN)->where('ends_at', $end)
            ->update(['status' => TeamGoal::REPLACED]);

        return TeamGoal::create(['meeting_id' => $meeting->id, 'agent_id' => $agent->id, 'set_by_agent_id' => $meeting->lead_agent_id, 'metric' => $item['indicador'],
            'target' => $item['alvo'], 'baseline' => $baseline, 'reason' => $item['motivo'], 'starts_at' => $now, 'ends_at' => $end]);
    }

    private function fill(TeamGoal $goal, TeamFacts $facts): void
    {
        $metrics = $facts->metrics([$goal->agent_id => $goal->agent->key]);
        $value = $metrics[$goal->metric] ?? null;
        $goal->result = is_numeric($value) ? (float) $value : null;
        $goal->sample = TeamFacts::sample($metrics, $goal->metric);
    }
}
