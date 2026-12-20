<?php

namespace App\Domain\Ai\Team;

use App\Domain\Ai\Runtime\Models\Execution;
use Illuminate\Support\Carbon;

/**
 * O que aconteceu num período e os índices de atendimento e de vendas de um conjunto de agentes (D-147).
 * Índice sem dados vem nulo: nunca vira zero.
 *
 * @phpstan-type Metrics array{conversas: int, respostas: int, falhas: int, tme_s: float|null, tma_s: float|null, nota_media: float|null, revisoes: int,
 *   graves: int, graves_pct: float|null, csat_pct: float|null, csat_media: float|null, csat_respostas: int, csat_perguntas: int, fcr_pct: float|null,
 *   resolvidas: int, vendas: int, conversao_pct: float|null, perdas: int, abandono_pct: float|null, abandonos: int, custo_micros: int,
 *   custo_venda_micros: int|null, funil: list<array{key: string, label: string, total: int}>, motivos_perda: array<string, int>}
 */
final readonly class TeamFacts
{
    /** Pausa maior que isto entre uma resposta e a próxima mensagem não conta como atendimento (TMA). */
    private const PAUSE_MIN = 30;

    /** Sem resposta do cliente há mais que isto, sem ter chegado ao fim: abandono. */
    private const ABANDON_H = 24;

    /**
     * @param  list<array{conversation: string, agent: string, etapa: string|null, status: string, from: Carbon, to: Carbon|null, replied: bool}>  $turns
     * @param  array<string, array<string, Carbon>>  $stages  conversa → etapa → última vez
     * @param  array<string, array{kind: string, at: Carbon}>  $resolved
     * @param  array<string, bool>  $returned
     * @param  array<string, Carbon>  $lastInbound
     * @param  list<array{agent: string, agent_id: string|null, supervisor: string, verdict: string, score: int|null}>  $reviews
     * @param  list<array{agent: string, score: int|null, asked: bool, answered: bool}>  $surveys
     * @param  array<string, int>  $costs
     * @param  array<string, string>  $lossReasons
     * @param  list<array{key: string, label: string}>  $funnel
     * @param  list<string>  $paused
     */
    public function __construct(
        public Carbon $start,
        public Carbon $end,
        public array $turns,
        public array $stages,
        public array $resolved,
        public array $returned,
        public array $lastInbound,
        public array $reviews,
        public array $surveys,
        public array $costs,
        public array $lossReasons,
        public array $funnel,
        public array $paused,
    ) {}

    /**
     * @param  array<string, string>  $agents  id → chave
     * @return Metrics
     */
    public function metrics(array $agents): array
    {
        $turns = array_values(array_filter($this->turns, fn (array $t) => in_array($t['agent'], $agents, true)));
        $replied = array_values(array_filter($turns, fn (array $t) => $t['replied']));
        $conversations = array_values(array_unique(array_column($turns, 'conversation')));
        $waits = array_map(fn (array $t) => self::seconds($t['from'], $t['to']), $replied);

        $resolved = array_filter($this->resolved, fn (array $r, string $id) => in_array($id, $conversations, true) && $r['at']->between($this->start, $this->end), ARRAY_FILTER_USE_BOTH);
        $sales = count(array_filter($resolved, fn (array $r) => $r['kind'] === 'venda'));
        $returned = count(array_intersect_key($this->returned, $resolved));

        $open = array_filter($conversations, fn (string $id) => ! isset($this->resolved[$id]) && array_intersect(array_keys($this->stages[$id] ?? []), $this->paused) === []);
        $abandoned = count(array_filter($open, fn (string $id) => isset($this->lastInbound[$id]) && $this->lastInbound[$id]->lessThan($this->end->copy()->subHours(self::ABANDON_H))));

        $reviews = array_filter($this->reviews, fn (array $r) => in_array($r['agent'], $agents, true) || isset($agents[(string) $r['agent_id']]));
        $scores = array_filter(array_column($reviews, 'score'), fn ($s) => $s !== null);
        $severe = count(array_filter($reviews, fn (array $r) => $r['verdict'] === 'grave'));

        $surveys = array_filter($this->surveys, fn (array $s) => isset($agents[$s['agent']]));
        $answers = array_filter(array_column(array_filter($surveys, fn (array $s) => $s['answered']), 'score'), fn ($s) => $s !== null);
        $cost = array_sum(array_intersect_key($this->costs, array_flip($conversations)));

        return [
            'conversas' => count($conversations),
            'respostas' => count($replied),
            'falhas' => count(array_filter($turns, fn (array $t) => $t['status'] === Execution::FAILED)),
            'tme_s' => self::average($waits),
            'tma_s' => self::average($this->handling($turns)),
            'nota_media' => self::average($scores),
            'revisoes' => count($reviews),
            'graves' => $severe,
            'graves_pct' => self::percent($severe, count($reviews)),
            // CSAT: parcela de notas 4 e 5.
            'csat_pct' => self::percent(count(array_filter($answers, fn (int $s) => $s >= 4)), count($answers)),
            'csat_media' => self::average($answers),
            'csat_respostas' => count($answers),
            'csat_perguntas' => count(array_filter($surveys, fn (array $s) => $s['asked'])),
            'fcr_pct' => self::percent(count($resolved) - $returned, count($resolved)),
            'resolvidas' => count($resolved),
            'vendas' => $sales,
            'conversao_pct' => self::percent($sales, count($conversations)),
            'perdas' => count($resolved) - $sales,
            'abandono_pct' => self::percent($abandoned, count($conversations)),
            'abandonos' => $abandoned,
            'custo_micros' => (int) $cost,
            'custo_venda_micros' => $sales > 0 ? (int) round($cost / $sales) : null,
            'funil' => $this->funnel($conversations),
            'motivos_perda' => array_count_values(array_intersect_key($this->lossReasons, $resolved)),
        ];
    }

    /**
     * Quantos dados sustentam um índice (para a amostra mínima das metas).
     *
     * @param  Metrics  $metrics
     */
    public static function sample(array $metrics, string $metric): int
    {
        return (int) match ($metric) {
            'nota_media', 'graves_pct' => $metrics['revisoes'],
            'csat_pct' => $metrics['csat_respostas'],
            'fcr_pct' => $metrics['resolvidas'],
            'tme_s' => $metrics['respostas'],
            default => $metrics['conversas'],
        };
    }

    /**
     * Conversas que chegaram a cada etapa OU passaram dela, na ordem do fluxo.
     *
     * @param  list<string>  $conversations
     * @return list<array{key: string, label: string, total: int}>
     */
    private function funnel(array $conversations): array
    {
        $order = array_flip(array_column($this->funnel, 'key'));
        $furthest = array_map(fn (string $id) => max([0, ...array_values(array_intersect_key($order, $this->stages[$id] ?? []))]), $conversations);

        return array_map(fn (array $s) => [...$s, 'total' => count(array_filter($furthest, fn (int $i) => $i >= $order[$s['key']]))], $this->funnel);
    }

    /**
     * Tempo ativo de cada conversa no período: das mensagens do cliente até as respostas, mais as pausas curtas entre elas.
     *
     * @param  list<array{conversation: string, agent: string, etapa: string|null, status: string, from: Carbon, to: Carbon|null, replied: bool}>  $turns
     * @return list<float>
     */
    private function handling(array $turns): array
    {
        $total = $last = [];
        foreach ($turns as $t) {
            if (! $t['replied']) {
                continue;
            }
            $id = $t['conversation'];
            $gap = isset($last[$id]) ? self::seconds($last[$id], $t['from']) : 0.0;
            $total[$id] = ($total[$id] ?? 0.0) + self::seconds($t['from'], $t['to']) + ($gap <= self::PAUSE_MIN * 60 ? $gap : 0.0);
            $last[$id] = $t['to'];
        }

        return array_values($total);
    }

    private static function seconds(Carbon $from, ?Carbon $to): float
    {
        return $to === null ? 0.0 : max(0.0, $from->diffInMilliseconds($to) / 1000);
    }

    /** @param array<int, int|float> $values */
    private static function average(array $values): ?float
    {
        return $values === [] ? null : round(array_sum($values) / count($values), 1);
    }

    private static function percent(int $part, int $total): ?float
    {
        return $total === 0 ? null : round(100 * $part / $total, 1);
    }
}
