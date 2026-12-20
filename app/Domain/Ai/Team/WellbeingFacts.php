<?php

namespace App\Domain\Ai\Team;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Supervision\Models\SupervisionReview;
use Illuminate\Support\Carbon;

/**
 * Níveis de 0 a 100 de um agente num período (D-151), sempre com as partes do cálculo. Parte sem dados sai
 * da conta e os pesos se ajustam; com poucos dados o nível vem nulo. Nos dois primeiros, mais é melhor; em
 * sobrecarga e delírio, mais é pior.
 *
 * @phpstan-type Level array{valor: int|null, partes: list<array{label: string, valor: string, pontos: int, peso: int}>}
 */
final readonly class WellbeingFacts
{
    /** Com menos chamadas que isto, uma falha isolada pareceria sobrecarga. */
    private const MIN_CALLS = 10;

    private const MIN_REVIEWS = 5;

    /** A partir daqui a conversa é longa: foi onde os erros graves começaram a crescer nos dados de 19/12/2026. */
    private const LONG_AFTER = 6;

    /** Metas, retornos e propostas são poucos por dia: para quem lidera, valem os dos últimos 7 dias. */
    private const SLOW_DAYS = 7;

    /**
     * Todas as listas são por id do agente e em ordem de horário (`at` em milissegundos).
     *
     * @param  array<string, list<array{agent: string, at: int, tokens: int, latency: int, failed: bool}>>  $calls
     * @param  array<string, list<array{agent: string, at: int, end: int, conversation: string, position: int}>>  $replies
     * @param  array<string, list<array{agent: string, at: int, score: int|null, replaced: bool, classified: bool, types: list<string>}>>  $reviews
     * @param  array<string, list<array{agent: string, at: int, praise: bool}>>  $feedbacks
     * @param  array<string, list<array{agent: string, at: int, hit: bool}>>  $goals
     * @param  array<string, list<array{agent: string, at: int, approved: bool}>>  $proposals
     */
    public function __construct(
        public array $calls,
        public array $replies,
        public array $reviews,
        public array $feedbacks,
        public array $goals,
        public array $proposals,
    ) {}

    /**
     * Quem lidera tem só satisfação e sobrecarga: ninguém revisa cada resposta dele.
     *
     * @return array{estado: string|null, tendencia: int|null, niveis: array<string, Level>}
     */
    public function levels(Agent $agent, Carbon $to, ?Carbon $from = null, bool $trend = true): array
    {
        $from ??= $to->copy()->subHours(Wellbeing::WINDOW_H);
        $a = $from->getTimestampMs();
        $b = $to->getTimestampMs();
        $levels = $this->base($agent, $a, $b);
        $happiness = self::happiness($levels);
        $previous = $trend ? $this->summary($agent, $a - ($b - $a), $a)['valor'] : null;

        return [
            'estado' => self::state($happiness['valor'], $levels['sobrecarga']['valor'], $levels['delirio']['valor']),
            'tendencia' => $previous !== null && $happiness['valor'] !== null ? $happiness['valor'] - $previous : null,
            'niveis' => $agent->isSupervisor() ? array_diff_key($levels, ['delirio' => 1]) : ['felicidade' => $happiness, ...$levels],
        ];
    }

    /** @return array{satisfacao: Level, sobrecarga: Level, delirio: Level} */
    private function base(Agent $agent, int $a, int $b): array
    {
        return ['satisfacao' => $agent->isSupervisor() ? $this->leaderSatisfaction($agent, $b) : $this->satisfaction($agent->id, $a, $b),
            'sobrecarga' => $this->overload($agent, $a, $b), 'delirio' => $this->delirium($agent->id, $a, $b)];
    }

    /** @return Level */
    private function summary(Agent $agent, int $a, int $b): array
    {
        return self::happiness($this->base($agent, $a, $b));
    }

    /** O que mais pede atenção vem primeiro. */
    private static function state(?int $happiness, ?int $overload, ?int $delirium): ?string
    {
        return match (true) {
            $delirium !== null && $delirium >= 60 => 'delirando',
            $overload !== null && $overload >= 60 => 'sobrecarregado',
            $happiness === null => null,
            $happiness >= 75 => 'feliz',
            $happiness >= 50 => 'tranquilo',
            default => 'insatisfeito',
        };
    }

    /**
     * @param  array{satisfacao: Level, sobrecarga: Level, delirio: Level}  $levels
     * @return Level
     */
    private static function happiness(array $levels): array
    {
        if ($levels['satisfacao']['valor'] === null) {
            return ['valor' => null, 'partes' => []];
        }
        $calm = fn (?int $v) => $v === null ? null : 100.0 - $v;

        return self::level([
            ['Satisfação', $levels['satisfacao']['valor'], $levels['satisfacao']['valor'].' de 100', 50],
            ['Sem sobrecarga', $calm($levels['sobrecarga']['valor']), 'sobrecarga '.$levels['sobrecarga']['valor'], 25],
            ['Sem delírio', $calm($levels['delirio']['valor']), 'delírio '.$levels['delirio']['valor'], 25],
        ]);
    }

    /** @return Level */
    private function satisfaction(string $id, int $a, int $b): array
    {
        $reviews = self::within($this->reviews[$id] ?? [], $a, $b);
        if (count($reviews) < self::MIN_REVIEWS) {
            return ['valor' => null, 'partes' => []];
        }
        $scores = array_filter(array_column($reviews, 'score'), fn ($s) => $s !== null);
        $score = $scores !== [] ? array_sum($scores) / count($scores) : null;
        $kept = count(array_filter($reviews, fn (array $r) => ! $r['replaced']));

        return self::level([
            ['Nota do supervisor', $score !== null ? $score * 10 : null, $score !== null ? self::number($score).' de 10' : '', 40],
            $this->praise($id, $a, $b, 20),
            ['Respostas aceitas sem correção', 100 * $kept / count($reviews), "$kept de ".count($reviews), 20],
            $this->goalsHit([$id], $b, 20),
        ]);
    }

    /**
     * Supervisor e gerente: o que ouviram, as metas de quem cuidam e as propostas que a pessoa aprovou.
     *
     * @return Level
     */
    private function leaderSatisfaction(Agent $agent, int $b): array
    {
        $mine = Agent::supervisionSettings($agent->publishedVersion->settings ?? [])['supervisiona'];
        $a = $b - self::SLOW_DAYS * 86_400_000;
        $decided = self::within($this->proposals[$agent->id] ?? [], $a, $b);
        $approved = count(array_filter($decided, fn (array $p) => $p['approved']));

        return self::level([
            $this->praise($agent->id, $a, $b, 35),
            $this->goalsHit($mine, $b, 35),
            ['Propostas aprovadas', $decided !== [] ? 100 * $approved / count($decided) : null, "$approved de ".count($decided), 30],
        ]);
    }

    /** @return array{0: string, 1: float|int|null, 2: string, 3: int} */
    private function praise(string $id, int $a, int $b, int $weight): array
    {
        $all = self::within($this->feedbacks[$id] ?? [], $a, $b);
        $praise = count(array_filter($all, fn (array $f) => $f['praise']));

        return ['Elogios entre elogios e broncas', $all !== [] ? 100 * $praise / count($all) : null, "$praise de ".count($all), $weight];
    }

    /**
     * @param  list<string>  $ids
     * @return array{0: string, 1: float|int|null, 2: string, 3: int}
     */
    private function goalsHit(array $ids, int $b, int $weight): array
    {
        $goals = array_merge([], ...array_map(fn (string $id) => self::within($this->goals[$id] ?? [], $b - self::SLOW_DAYS * 86_400_000, $b), $ids));
        $hit = count(array_filter($goals, fn (array $g) => $g['hit']));

        return ['Metas atingidas em 7 dias', $goals !== [] ? 100 * $hit / count($goals) : null, "$hit de ".count($goals), $weight];
    }

    /** @return Level */
    private function overload(Agent $agent, int $a, int $b): array
    {
        $history = $this->calls[$agent->id] ?? [];
        $calls = self::within($history, $a, $b);
        if (count($calls) < self::MIN_CALLS) {
            return ['valor' => null, 'partes' => []];
        }
        $ok = array_values(array_filter($calls, fn (array $c) => ! $c['failed']));
        $failed = count($calls) - count($ok);
        $past = array_values(array_filter($history, fn (array $c) => ! $c['failed'] && $c['at'] < $b));
        $tokens = self::mean(array_column($ok, 'tokens'));
        $latency = self::mean(array_column($ok, 'latency'));
        // O normal dele: o contexto quando a conversa está começando e o tempo de resposta típico.
        $light = self::percentile(array_column($past, 'tokens'), 0.1);
        $typical = self::percentile(array_column($past, 'latency'), 0.5);
        $known = count($past) >= 20;

        $parts = [
            ['Tamanho do que precisa ler', $known && $tokens !== null && $light > 0 ? self::scale($tokens / $light, 1, 1.6) : null, self::number(($tokens ?? 0) / 1000).' mil tokens (leve: '.self::number($light / 1000).' mil)', 30],
            ['Demora para responder', $known && $latency !== null && $typical > 0 ? self::scale($latency / $typical, 1, 2.5) : null, self::number(($latency ?? 0) / 1000).' s (típico: '.self::number($typical / 1000).' s)', 15],
            ['Falhas nas chamadas', self::scale($failed / max(20, count($calls)), 0, 0.1), "$failed de ".count($calls), 15],
        ];
        if (! $agent->isSupervisor()) {
            $replies = self::within($this->replies[$agent->id] ?? [], $a, $b);
            $long = count(array_filter($replies, fn (array $r) => $r['position'] > self::LONG_AFTER));
            $peak = self::peak($replies);
            $parts[] = ['Respostas em conversas longas', $replies !== [] ? self::scale($long / count($replies), 0, 0.5) : null, "$long de ".count($replies).' depois da '.self::LONG_AFTER.'ª resposta', 25];
            $parts[] = ['Clientes ao mesmo tempo', $replies !== [] ? self::scale($peak, 1, 5) : null, "até $peak", 15];
        }

        return self::level($parts);
    }

    /** @return Level */
    private function delirium(string $id, int $a, int $b): array
    {
        $reviews = array_values(array_filter(self::within($this->reviews[$id] ?? [], $a, $b), fn (array $r) => $r['classified']));
        $total = count($reviews);
        if ($total < self::MIN_REVIEWS) {
            return ['valor' => null, 'partes' => []];
        }
        $hit = count(array_filter($reviews, fn (array $r) => $r['types'] !== []));
        // 30% das respostas com delírio já é o máximo da escala.
        $level = self::level([['Respostas com delírio', self::scale($hit / $total, 0, 0.3), "$hit de $total", 100]]);
        foreach (array_count_values(array_merge([], ...array_column($reviews, 'types'))) as $type => $n) {
            $level['partes'][] = ['label' => SupervisionReview::ERROR_TYPES[$type], 'valor' => "$n de $total", 'pontos' => (int) round(self::scale($n / $total, 0, 0.3)), 'peso' => 0];
        }

        return $level;
    }

    /**
     * @param  list<array{0: string, 1: float|int|null, 2: string, 3: int}>  $parts  rótulo, pontos, valor, peso
     * @return Level
     */
    private static function level(array $parts): array
    {
        $parts = array_values(array_filter($parts, fn (array $p) => $p[1] !== null));
        $weights = array_sum(array_column($parts, 3));
        if ($weights === 0) {
            return ['valor' => null, 'partes' => []];
        }

        return [
            'valor' => (int) round(array_sum(array_map(fn (array $p) => $p[1] * $p[3], $parts)) / $weights),
            'partes' => array_map(fn (array $p) => ['label' => $p[0], 'valor' => $p[2], 'pontos' => (int) round((float) $p[1]), 'peso' => (int) round(100 * $p[3] / $weights)], $parts),
        ];
    }

    /**
     * Quantas conversas diferentes ele respondia ao mesmo tempo, no pico.
     *
     * @param  list<array{agent: string, at: int, end: int, conversation: string, position: int}>  $replies
     */
    private static function peak(array $replies): int
    {
        $peak = 0;
        foreach ($replies as $i => $r) {
            $open = [$r['conversation'] => true];
            for ($j = $i - 1; $j >= 0 && $j >= $i - 50; $j--) {
                if ($replies[$j]['end'] > $r['at']) {
                    $open[$replies[$j]['conversation']] = true;
                }
            }
            $peak = max($peak, count($open));
        }

        return $peak;
    }

    /**
     * @template T of array{at: int}
     *
     * @param  list<T>  $rows
     * @return list<T>
     */
    private static function within(array $rows, int $a, int $b): array
    {
        return array_values(array_filter($rows, fn (array $r) => $r['at'] >= $a && $r['at'] < $b));
    }

    private static function scale(float $value, float $zero, float $hundred): float
    {
        return max(0.0, min(100.0, 100 * ($value - $zero) / ($hundred - $zero)));
    }

    /** @param list<int> $values */
    private static function mean(array $values): ?float
    {
        return $values === [] ? null : array_sum($values) / count($values);
    }

    /** @param list<int> $values */
    private static function percentile(array $values, float $p): float
    {
        sort($values);

        return $values === [] ? 0.0 : (float) $values[(int) floor($p * (count($values) - 1))];
    }

    private static function number(float $v): string
    {
        return rtrim(rtrim(number_format($v, 1, ',', '.'), '0'), ',');
    }
}
