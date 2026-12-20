<?php

namespace App\Http\Controllers\App;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Management\Models\ManagementProposal;
use App\Domain\Ai\Team\MeetingCalendar;
use App\Domain\Ai\Team\MeetingContract;
use App\Domain\Ai\Team\MeetingRoom;
use App\Domain\Ai\Team\Models\AgentAlert;
use App\Domain\Ai\Team\Models\TeamGoal;
use App\Domain\Ai\Team\Models\TeamMeeting;
use App\Domain\Ai\Team\Models\TeamMeetingEntry;
use App\Domain\Ai\Team\OfficeState;
use App\Domain\Ai\Team\Team;
use App\Domain\Ai\Team\TeamMetrics;
use App\Domain\Ai\Team\TeamRanking;
use App\Domain\Ai\Team\TeamRoster;
use App\Domain\Ai\Team\TeamSettings;
use App\Domain\Ai\Team\Wellbeing;
use App\Domain\Panel\AuditLogger;
use App\Http\Controllers\App\Concerns\PanelContext;
use App\Jobs\TeamMeetingJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Equipes no painel (D-146 a D-149): escritório ao vivo, reuniões e desempenho. Ver: todos; convocar reunião: operador ou admin. */
final class TeamController
{
    use PanelContext;

    private const KINDS = [TeamMeeting::DAILY, TeamMeeting::CHECKPOINT, TeamMeeting::DAY_REVIEW, TeamMeeting::WEEKLY, TeamMeeting::AD_HOC];

    /** Dias na evolução do bem-estar. */
    private const MOOD_DAYS = 14;

    public function alerts(): JsonResponse
    {
        return response()->json(self::openAlerts());
    }

    /** Dispensar: o aviso fecha para todos; se o problema continuar, as próximas revisões abrem outro. Correções pendentes seguem em Gestão. */
    public function closeAlert(Request $request, AuditLogger $audit, string $alert): JsonResponse
    {
        $this->ensureOperator($request);
        $model = AgentAlert::query()->findOrFail($alert);
        if ($model->closed_at === null) {
            $model->update(['closed_at' => now(), 'closed_by' => AuditLogger::actor($this->user($request))]);
            $audit->log('close_agent_alert', $model, after: ['aviso' => $model->text]);
        }

        return response()->json(self::openAlerts());
    }

    /** @return list<array<string, mixed>> */
    public static function openAlerts(): array
    {
        return array_values(AgentAlert::query()->whereNull('closed_at')->with('agent')
            ->withCount(['proposals as pending_count' => fn ($q) => $q->where('status', ManagementProposal::PENDING)])->orderByDesc('created_at')->limit(5)->get()
            ->map(fn (AgentAlert $a) => ['id' => $a->id, 'agent' => $a->agent_id, 'name' => $a->agent->name, 'text' => $a->text, 'at' => $a->created_at->toIso8601String(),
                'analysis' => $a->shownStatus(), 'pending' => (int) $a->getAttribute('pending_count')])->all());
    }

    public function office(OfficeState $office): Response
    {
        return Inertia::render('Office/Index', ['office' => $office->snapshot(), 'tenantId' => $this->tenant()->id]);
    }

    public function officeState(OfficeState $office): JsonResponse
    {
        return response()->json($office->snapshot());
    }

    public function meetings(Request $request, TeamRoster $roster, ?string $meeting = null): Response
    {
        $filters = $request->validate(['equipe' => ['nullable', 'uuid'], 'tipo' => ['nullable', Rule::in(self::KINDS)]]);
        $teams = $roster->teams();
        $on = TeamSettings::meetings($this->tenant());
        $selected = $meeting !== null && Str::isUuid($meeting) ? TeamMeeting::query()->findOrFail($meeting) : null;
        abort_if($meeting !== null && $selected === null, 404);

        $page = TeamMeeting::query()->when($filters['equipe'] ?? null, fn ($q, $id) => $q->where('supervisor_id', $id))->when($filters['tipo'] ?? null, fn ($q, $kind) => $q->where('kind', $kind))
            ->orderByDesc('scheduled_for')->simplePaginate(30)->withQueryString();
        $names = Agent::query()->pluck('name', 'id');

        return Inertia::render('Meetings/Index', [
            'meetings' => collect($page->items())->map(fn (TeamMeeting $m) => $this->row($m, (string) ($names[$m->supervisor_id] ?? '?')))->values(),
            'pages' => ['next' => $page->nextPageUrl(), 'prev' => $page->previousPageUrl()],
            'filters' => ['equipe' => $filters['equipe'] ?? null, 'tipo' => $filters['tipo'] ?? null],
            'teams' => array_map(fn (Team $t) => ['id' => $t->id(), 'name' => $t->name(), 'ready' => $t->agents->isNotEmpty()], $teams),
            'agenda' => $on ? array_map(fn (array $s) => ['team' => $s['team']->name(), 'kind' => $s['kind'], 'title' => MeetingContract::title($s['kind']), 'lead' => $s['team']->lead($s['kind'])->name,
                'at' => $s['at']->toIso8601String()], MeetingCalendar::between(array_values(array_filter($teams, fn (Team $t) => $t->agents->isNotEmpty())), now(), now()->addDay())) : [],
            'meetingsOn' => $on,
            'selected' => $selected !== null ? $this->detail($selected) : null,
            'canCall' => $this->user($request)->canOperate(),
        ]);
    }

    public function meetingState(string $meeting): JsonResponse
    {
        return response()->json($this->detail(TeamMeeting::query()->findOrFail($meeting)));
    }

    public function callMeeting(Request $request, TeamRoster $roster, MeetingRoom $room, AuditLogger $audit): RedirectResponse
    {
        $this->ensureOperator($request);
        $data = $request->validate(['team' => ['required', 'uuid'], 'period' => ['required', Rule::in(['hoje', '24h', '7d'])], 'request' => ['nullable', 'string', 'max:2000']]);
        $team = $roster->find($data['team']);
        if ($team === null || $team->agents->isEmpty()) {
            return back()->with('error', 'Esta equipe não tem agentes de atendimento publicados.');
        }
        if (TeamMeeting::query()->happening()->exists()) {
            return back()->with('error', 'Já há uma equipe em reunião. Espere terminar, para não faltar gente no atendimento.');
        }
        $now = now();
        [$start] = $this->period($data['period'], $now);
        $by = AuditLogger::actor($this->user($request));
        $topic = trim((string) ($data['request'] ?? ''));
        $meeting = $room->open($team, TeamMeeting::AD_HOC, $now, $start, $now, request: $topic !== '' ? $topic : null, by: $by);
        if ($meeting === null) {
            return back()->with('error', 'A reunião não pôde ser aberta. Tente de novo.');
        }
        $audit->log('call_team_meeting', $meeting, after: ['equipe' => $team->name(), 'pauta' => $topic]);
        TeamMeetingJob::dispatch($meeting->tenant_id, $meeting->id);

        return redirect()->to($this->panelUrl('reunioes/'.$meeting->id));
    }

    public function performance(Request $request, TeamRoster $roster, TeamMetrics $metrics, TeamRanking $ranking, Wellbeing $wellbeing): Response
    {
        $filters = $request->validate(['periodo' => ['nullable', Rule::in(['hoje', '24h', '7d', '30d'])], 'equipe' => ['nullable', 'uuid']]);
        $period = $filters['periodo'] ?? '7d';
        $teams = $roster->teams();
        $now = now();
        [$start, $before] = $this->period($period, $now);
        $facts = $metrics->load($start, $now);
        $previous = $metrics->load($before, $start);
        $scope = array_filter($teams, fn (Team $t) => ! isset($filters['equipe']) || $t->id() === $filters['equipe']);
        $keys = [];
        $agents = [];
        foreach ($scope as $team) {
            $keys += TeamMetrics::keys($team->agents);
            foreach ($team->agents as $agent) {
                $agents[$agent->id] = ['id' => $agent->id, 'name' => $agent->name, 'shape' => $agent->avatar_shape, 'color' => $agent->avatar_color,
                    'metrics' => $facts->metrics([$agent->id => $agent->key])];
            }
        }
        $people = collect();
        foreach ($scope as $team) {
            $people = $people->union($team->agents)->union(array_filter([$team->supervisor->id => $team->supervisor, $team->manager->id ?? '' => $team->manager]));
        }
        $goals = TeamGoal::query()->whereIn('agent_id', array_keys($keys))->where('status', '!=', TeamGoal::REPLACED)->with('agent')->orderByDesc('ends_at')->orderByDesc('created_at')->limit(20)->get();

        return Inertia::render('Performance/Index', [
            'period' => $period,
            'team' => $filters['equipe'] ?? null,
            'teams' => array_map(fn (Team $t) => ['id' => $t->id(), 'name' => $t->name()], $teams),
            'metrics' => $facts->metrics($keys),
            'before' => $previous->metrics($keys),
            'agents' => array_values($agents),
            'ranking' => $ranking->build($teams, $facts, $previous),
            'goals' => $goals->map(fn (TeamGoal $g) => $this->goal($g))->values(),
            'wellbeing' => $people->isEmpty() ? [] : collect($wellbeing->history($people, self::MOOD_DAYS))->map(fn (array $days, string $id) => ['id' => $id, 'name' => $people[$id]->name,
                'shape' => $people[$id]->avatar_shape, 'color' => $people[$id]->avatar_color, 'days' => $days])->values(),
            'csatOn' => TeamSettings::csat($this->tenant()),
            'simulator' => TeamSettings::simulator($this->tenant()),
        ]);
    }

    /** @return array{0: Carbon, 1: Carbon} começo do período e começo do período anterior de mesma duração */
    private function period(string $period, Carbon $now): array
    {
        $today = $now->copy()->setTimezone((string) config('ane.team.timezone'))->startOfDay()->utc();
        $start = match ($period) {
            'hoje' => $today,
            '24h' => $now->copy()->subDay(),
            '30d' => $now->copy()->subDays(30),
            default => $now->copy()->subDays(7),
        };

        return [$start, $start->copy()->subSeconds((int) $start->diffInSeconds($now))];
    }

    /** @return array<string, mixed> */
    private function row(TeamMeeting $m, string $supervisor): array
    {
        return ['id' => $m->id, 'team' => 'Equipe '.$supervisor, 'kind' => $m->kind, 'title' => MeetingContract::title($m->kind), 'status' => $m->isHappening() ? TeamMeeting::RUNNING : $m->status,
            'scheduledFor' => $m->scheduled_for->toIso8601String(), 'request' => $m->request];
    }

    /** @return array<string, mixed> */
    private function detail(TeamMeeting $m): array
    {
        $m->load(['supervisor', 'lead']);
        $happening = $m->isHappening();
        $entries = TeamMeetingEntry::query()->where('meeting_id', $m->id)->where('said_at', '<=', TeamMetrics::sql(now()))->orderBy('seq')->get();
        $ids = array_unique([...$m->participants, ...$entries->pluck('agent_id')->filter()->all(), ...$entries->pluck('to_agent_id')->filter()->all()]);

        return [
            ...$this->row($m, $m->supervisor->name),
            'happening' => $happening,
            'lead' => $m->lead_agent_id,
            'participants' => $m->participants,
            'people' => Agent::query()->whereIn('id', $ids)->get()->mapWithKeys(fn (Agent $a) => [$a->id => ['id' => $a->id, 'name' => $a->name, 'role' => $a->role, 'shape' => $a->avatar_shape, 'color' => $a->avatar_color]]),
            'startedAt' => $m->started_at?->toIso8601String(),
            'finishedAt' => $happening ? null : $m->finished_at?->toIso8601String(),
            'periodStart' => $m->period_start->toIso8601String(),
            'periodEnd' => $m->period_end->toIso8601String(),
            'requestedBy' => $m->requested_by !== null ? str_replace('painel:', '', $m->requested_by) : null,
            'entries' => $entries->map(fn (TeamMeetingEntry $e) => ['id' => $e->id, 'kind' => $e->kind, 'from' => $e->agent_id, 'to' => $e->to_agent_id, 'topic' => $e->topic, 'text' => $e->text,
                'at' => $e->said_at->toIso8601String()])->values(),
            'metrics' => $m->metrics['equipe'] ?? null,
            'before' => $m->metrics['anterior'] ?? null,
            'minutes' => $happening ? null : $m->minutes,
            'goals' => $happening ? [] : TeamGoal::query()->where('meeting_id', $m->id)->with('agent')->orderBy('created_at')->get()->map(fn (TeamGoal $g) => $this->goal($g))->values(),
            'proposals' => $happening ? [] : ManagementProposal::query()->where('meeting_id', $m->id)->orderBy('created_at')->get()->map(fn (ManagementProposal $p) => ['id' => $p->id, 'title' => $p->title, 'status' => $p->status])->values(),
            'error' => $m->error,
            'modelLabel' => $m->model_label,
            'costMicros' => $m->cost_micros,
        ];
    }

    /** @return array<string, mixed> */
    private function goal(TeamGoal $g): array
    {
        return ['id' => $g->id, 'agent' => $g->agent->name, 'label' => $g->label(), 'reason' => $g->reason, 'status' => $g->status, 'baseline' => TeamGoal::format($g->metric, $g->baseline),
            'result' => $g->result !== null ? TeamGoal::format($g->metric, $g->result) : null, 'endsAt' => $g->ends_at->toIso8601String(), 'meetingId' => $g->meeting_id];
    }
}
