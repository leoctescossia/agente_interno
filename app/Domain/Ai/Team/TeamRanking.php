<?php

namespace App\Domain\Ai\Team;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Team\Models\TeamGoal;

/**
 * Classificação de 0 a 100 (D-147). Cada índice vira pontos e entra com um peso; índice sem dados sai da
 * conta e os outros pesos se ajustam. O cálculo inteiro vai para a tela.
 *
 * Supervisores e gerentes são medidos pelo resultado da equipe, SEM a nota de qualidade: quem dá essa
 * nota é o próprio supervisor, e contar com ela premiaria nota inflada.
 */
final class TeamRanking
{
    private const SERVICE = ['nota_media' => 30, 'graves_pct' => 15, 'conversao_pct' => 20, 'csat_pct' => 15, 'fcr_pct' => 10, 'tme_s' => 10];

    private const LEADER = ['conversao_pct' => 35, 'csat_pct' => 25, 'metas_pct' => 15, 'fcr_pct' => 15, 'tme_s' => 10];

    /**
     * @param  list<Team>  $teams
     * @return array{equipes: list<array<string, mixed>>, atendentes: list<array<string, mixed>>, supervisores: list<array<string, mixed>>, gerentes: list<array<string, mixed>>}
     */
    public function build(array $teams, TeamFacts $facts, ?TeamFacts $before = null): array
    {
        $goals = TeamGoal::query()->whereIn('status', [TeamGoal::MET, TeamGoal::MISSED])->whereBetween('evaluated_at', [$facts->start, $facts->end])->get(['agent_id', 'status'])
            ->groupBy('agent_id')->map(fn ($g) => [$g->where('status', TeamGoal::MET)->count(), $g->count()])->all();

        $boards = ['equipes' => [], 'atendentes' => [], 'supervisores' => [], 'gerentes' => []];
        $agents = $managers = [];
        foreach ($teams as $team) {
            $keys = TeamMetrics::keys($team->agents);
            $boards['equipes'][] = $this->row(self::person($team->supervisor, $team->name()), $keys, self::SERVICE, $facts, $before, $goals);
            $boards['supervisores'][] = $this->row(self::person($team->supervisor), $keys, self::LEADER, $facts, $before, $goals);
            $agents += $team->agents->all();
            if ($team->manager !== null) {
                $managers[$team->manager->id] ??= ['agent' => $team->manager, 'keys' => []];
                $managers[$team->manager->id]['keys'] += $keys;
            }
        }
        foreach ($agents as $agent) {
            $boards['atendentes'][] = $this->row(self::person($agent), [$agent->id => $agent->key], self::SERVICE, $facts, $before, $goals);
        }
        foreach ($managers as $m) {
            $boards['gerentes'][] = $this->row(self::person($m['agent']), $m['keys'], self::LEADER, $facts, $before, $goals);
        }

        return array_map(self::sort(...), $boards);
    }

    /**
     * @param  array<string, mixed>  $who
     * @param  array<string, string>  $keys
     * @param  array<string, int>  $weights
     * @param  array<string, array{0: int, 1: int}>  $goals
     * @return array<string, mixed>
     */
    private function row(array $who, array $keys, array $weights, TeamFacts $facts, ?TeamFacts $before, array $goals): array
    {
        $metrics = $facts->metrics($keys);
        $mine = array_intersect_key($goals, $keys);
        $total = array_sum(array_column($mine, 1));
        $values = [...$metrics, 'metas_pct' => $total > 0 ? round(100 * array_sum(array_column($mine, 0)) / $total, 1) : null];
        $parts = self::parts($values, $weights);
        $score = self::score($parts);
        $min = (int) config('ane.team.ranking_min_conversations');

        $previous = null;
        if ($before !== null) {
            $old = $before->metrics($keys);
            // Sem as metas dos dois lados, para comparar a mesma conta.
            $now = self::score(self::parts([...$metrics, 'metas_pct' => null], $weights));
            $then = $old['conversas'] >= $min ? self::score(self::parts([...$old, 'metas_pct' => null], $weights)) : null;
            $previous = $now !== null && $then !== null ? round($now - $then, 1) : null;
        }

        return [...$who, 'nota' => $score, 'classificado' => $score !== null && $metrics['conversas'] >= $min, 'variacao' => $previous,
            'conversas' => $metrics['conversas'], 'minimo' => $min, 'partes' => $parts];
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, int>  $weights
     * @return list<array{key: string, label: string, peso: int, peso_real: float|null, valor: string, pontos: float|null}>
     */
    private static function parts(array $values, array $weights): array
    {
        $used = array_sum(array_filter($weights, fn (int $w, string $k) => ($values[$k] ?? null) !== null, ARRAY_FILTER_USE_BOTH));
        $out = [];
        foreach ($weights as $key => $weight) {
            $value = $values[$key] ?? null;
            $out[] = [
                'key' => $key,
                'label' => $key === 'metas_pct' ? 'Metas da equipe batidas' : TeamGoal::METRICS[$key]['label'],
                'peso' => $weight,
                'peso_real' => $value !== null && $used > 0 ? round(100 * $weight / $used, 1) : null,
                'valor' => $key === 'metas_pct' ? ($value === null ? 'sem dados' : str_replace('.', ',', (string) $value).'%') : TeamGoal::format($key, $value),
                'pontos' => $value === null ? null : round(self::points($key, (float) $value), 1),
            ];
        }

        return $out;
    }

    public static function points(string $key, float $value): float
    {
        return max(0.0, min(100.0, match ($key) {
            'nota_media' => $value * 10,
            'graves_pct' => 100 - 4 * $value, // 25% de erros graves zera
            'conversao_pct' => 100 * $value / (float) config('ane.team.conversion_reference_pct'),
            'tme_s' => 100 * (120 - $value) / (120 - 15), // até 15 s = 100; 2 min = 0
            default => $value,
        }));
    }

    /** @param list<array{peso: int, pontos: float|null}> $parts */
    private static function score(array $parts): ?float
    {
        $known = array_filter($parts, fn (array $p) => $p['pontos'] !== null);
        $weight = array_sum(array_column($known, 'peso'));

        return $weight === 0 ? null : round(array_sum(array_map(fn (array $p) => $p['peso'] * $p['pontos'], $known)) / $weight, 1);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function sort(array $rows): array
    {
        usort($rows, fn (array $a, array $b) => [$b['classificado'], $b['nota'] ?? -1, $a['name']] <=> [$a['classificado'], $a['nota'] ?? -1, $b['name']]);
        $position = 0;

        return array_map(function (array $r) use (&$position): array {
            return [...$r, 'posicao' => $r['classificado'] ? ++$position : null];
        }, $rows);
    }

    /** @return array<string, mixed> */
    private static function person(Agent $agent, ?string $name = null): array
    {
        return ['id' => $agent->id, 'name' => $name ?? $agent->name, 'role' => $agent->role, 'shape' => $agent->avatar_shape, 'color' => $agent->avatar_color];
    }
}
