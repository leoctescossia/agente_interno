<?php

namespace App\Domain\Ai\Team;

use App\Domain\Ai\Team\Models\TeamMeeting;
use Illuminate\Support\Carbon;

/**
 * Agenda das equipes (D-148), no horário de Brasília: 6h Daily (na segunda, a semanal no lugar),
 * 12h e 18h checkpoint, 0h fechamento do dia. Uma equipe por vez, a cada 15 minutos.
 */
final class MeetingCalendar
{
    /**
     * Reuniões com horário em (from, to], em ordem.
     *
     * @param  list<Team>  $teams
     * @return list<array{team: Team, kind: string, at: Carbon, start: Carbon, end: Carbon}>
     */
    public static function between(array $teams, Carbon $from, Carbon $to): array
    {
        $tz = (string) config('ane.team.timezone');
        $stagger = (int) config('ane.team.stagger_min');
        $out = [];
        for ($day = $from->copy()->setTimezone($tz)->startOfDay(); $day->lessThanOrEqualTo($to); $day = $day->copy()->addDay()) {
            foreach ([0, 6, 12, 18] as $hour) {
                [$kind, $start, $end] = self::slot($day, $hour);
                foreach ($teams as $i => $team) {
                    $at = $day->copy()->setTime($hour, 0)->addMinutes($i * $stagger);
                    if ($at->greaterThan($from) && $at->lessThanOrEqualTo($to)) {
                        $out[] = ['team' => $team, 'kind' => $kind, 'at' => $at->utc(), 'start' => $start->copy()->utc(), 'end' => $end->copy()->utc()];
                    }
                }
            }
        }
        usort($out, fn (array $a, array $b) => $a['at'] <=> $b['at']);

        return $out;
    }

    /** @return array{0: string, 1: Carbon, 2: Carbon} tipo e período analisado */
    private static function slot(Carbon $day, int $hour): array
    {
        $at = $day->copy()->setTime($hour, 0);

        return match ($hour) {
            0 => [TeamMeeting::DAY_REVIEW, $at->copy()->subDay(), $at],
            6 => $day->isMonday() ? [TeamMeeting::WEEKLY, $day->copy()->subWeek(), $day->copy()] : [TeamMeeting::DAILY, $at->copy()->subDay(), $at],
            default => [TeamMeeting::CHECKPOINT, $at->copy()->subHours(6), $at],
        };
    }

    /** Até quando vale uma meta definida nesta reunião: o fim do dia (Daily) ou da semana (semanal). */
    public static function goalEnd(string $kind, Carbon $at): ?Carbon
    {
        $local = $at->copy()->setTimezone((string) config('ane.team.timezone'));

        return match ($kind) {
            TeamMeeting::DAILY => $local->addDay()->startOfDay()->utc(),
            TeamMeeting::WEEKLY => $local->next(Carbon::MONDAY)->startOfDay()->utc(),
            default => null,
        };
    }
}
