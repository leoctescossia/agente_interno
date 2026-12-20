<?php

namespace App\Domain\Ai\Team;

use App\Domain\Ai\Team\Models\TeamMeeting;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\TeamMeetingJob;
use Illuminate\Support\Carbon;

/** Roda a cada minuto: começa a próxima reunião devida (uma equipe por vez) e registra as perdidas. */
final class MeetingScheduler
{
    /** Passou disso sem terminar: o processo morreu no meio. */
    private const STUCK_MIN = 20;

    /** Até onde procura reuniões perdidas depois de o computador ficar desligado. */
    private const LOOKBACK_DAYS = 7;

    public function __construct(private readonly TenantContext $tenants, private readonly TeamRoster $roster, private readonly MeetingRoom $room) {}

    public function tick(?Carbon $now = null): ?TeamMeeting
    {
        $now ??= now();
        $tenant = $this->tenants->tenant();
        if (! TeamSettings::meetings($tenant)) {
            return null;
        }
        $since = data_get($tenant->settings, TeamSettings::SINCE);
        if (! is_string($since)) {
            TeamSettings::save($tenant, [TeamSettings::SINCE => $now->toIso8601String()]);

            return null;
        }

        foreach (TeamMeeting::query()->where('status', TeamMeeting::RUNNING)->where('started_at', '<', $now->copy()->subMinutes(self::STUCK_MIN))->get() as $stuck) {
            $this->room->fail($stuck, 'A reunião foi interrompida (o sistema parou no meio).');
        }

        // Só equipes com quem atender; a conferência usa a agenda desde a ativação ou dos últimos dias.
        $teams = array_values(array_filter($this->roster->teams(), fn (Team $t) => $t->agents->isNotEmpty()));
        $from = Carbon::parse($since)->max($now->copy()->subDays(self::LOOKBACK_DAYS));
        $slots = MeetingCalendar::between($teams, $from, $now);
        if ($slots === []) {
            return null;
        }
        $known = TeamMeeting::query()->where('scheduled_for', '>', $from->copy()->subMinute())->get(['id', 'supervisor_id', 'kind', 'scheduled_for'])
            ->mapWithKeys(fn (TeamMeeting $m) => [self::key($m->supervisor_id, $m->scheduled_for) => true])->all();
        $busy = TeamMeeting::query()->happening()->exists();

        foreach ($slots as $slot) {
            $team = $slot['team'];
            // Pela hora, e não pelo tipo: mudança de agenda não repete uma reunião que já aconteceu.
            if (isset($known[self::key($team->id(), $slot['at'])]) || $slot['at']->lessThan($team->supervisor->created_at)) {
                continue;
            }
            if ($slot['at']->diffInMinutes($now) > (int) config('ane.team.max_delay_min')) {
                $this->room->open($team, $slot['kind'], $slot['at'], $slot['start'], $slot['end'], TeamMeeting::MISSED);

                continue;
            }
            if ($busy) {
                return null; // nunca duas equipes em reunião ao mesmo tempo: fica para o próximo minuto
            }
            $meeting = $this->room->open($team, $slot['kind'], $slot['at'], $slot['start'], $slot['end']);
            if ($meeting !== null) {
                TeamMeetingJob::dispatch($meeting->tenant_id, $meeting->id);

                return $meeting;
            }
        }

        return null;
    }

    private static function key(string $supervisorId, Carbon $at): string
    {
        return $supervisorId.'|'.$at->getTimestamp();
    }
}
