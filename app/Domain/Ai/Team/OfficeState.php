<?php

namespace App\Domain\Ai\Team;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Runtime\Models\Execution;
use App\Domain\Ai\Supervision\Models\SupervisionReview;
use App\Domain\Ai\Team\Models\TeamMeeting;
use App\Domain\Ai\Team\Models\TeamMeetingEntry;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Onde cada agente está e o que está fazendo agora (D-149). Só fatos: a presença vem das chamadas ao
 * modelo em andamento e das reuniões abertas; nada é encenado.
 */
final class OfficeState
{
    private const DOING = ['agente' => 'atendendo', 'supervisao' => 'revisando', 'gestao' => 'analisando', 'reuniao' => 'reuniao'];

    public function __construct(private readonly TenantContext $tenants, private readonly TeamRoster $roster, private readonly TeamMetrics $metrics, private readonly Wellbeing $wellbeing) {}

    /** @return array<string, mixed> */
    public function snapshot(): array
    {
        $tenant = $this->tenants->tenant();
        $teams = $this->roster->teams();
        $agents = Agent::query()->active()->whereNotNull('published_version_id')->with('publishedVersion')->orderBy('name')->get()->keyBy('id');
        $meetings = TeamMeeting::query()->happening()->orderBy('started_at')->get();
        $today = $this->today($agents);
        $mood = Cache::remember('ane:escritorio:bem-estar:'.$tenant->id, 60, fn () => $this->wellbeing->now($agents));

        $people = [];
        foreach ($agents as $agent) {
            $presence = AgentPresence::of($tenant->id, $agent->key);
            $meeting = $meetings->first(fn (TeamMeeting $m) => in_array($agent->id, $m->participants, true));
            $status = self::DOING[$presence['doing'] ?? ''] ?? 'livre';
            // Cliente primeiro: quem está atendendo fica (ou volta) na PA, mesmo com a equipe em reunião.
            $inRoom = $meeting !== null && in_array($status, ['livre', 'reuniao'], true);
            $people[] = [
                'id' => $agent->id, 'name' => $agent->name, 'role' => $agent->role, 'shape' => $agent->avatar_shape, 'color' => $agent->avatar_color,
                'level' => ! $agent->isSupervisor() ? 'atendente' : Agent::supervisionSettings($agent->publishedVersion->settings ?? [])['nivel'],
                'status' => $inRoom ? 'reuniao' : ($status === 'reuniao' ? 'livre' : $status),
                'place' => $inRoom ? 'sala' : 'pa',
                'leftMeeting' => $meeting !== null && ! $inRoom,
                'conversation' => $status === 'atendendo' || $status === 'revisando' ? ($presence['conversation'] ?? null) : null,
                'today' => $today[$agent->id] ?? null,
                'mood' => $mood[$agent->id] ?? null,
            ];
        }

        $next = TeamSettings::meetings($tenant)
            ? array_slice(MeetingCalendar::between(array_values(array_filter($teams, fn (Team $t) => $t->agents->isNotEmpty())), now(), now()->addDay()), 0, 4) : [];

        return [
            'people' => $people,
            'teams' => array_map(fn (Team $t) => ['id' => $t->id(), 'name' => $t->name(), 'manager' => $t->manager?->id, 'agents' => array_map(strval(...), $t->agents->keys()->all())], $teams),
            'meetings' => $meetings->map(fn (TeamMeeting $m) => $this->meeting($m))->values()->all(),
            'next' => array_map(fn (array $s) => ['team' => $s['team']->name(), 'kind' => $s['kind'], 'title' => MeetingContract::title($s['kind']), 'at' => $s['at']->toIso8601String()], $next),
            'feed' => $this->feed($agents),
            'meetingsOn' => TeamSettings::meetings($tenant),
            'now' => now()->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function meeting(TeamMeeting $meeting): array
    {
        $current = TeamMeetingEntry::query()->where('meeting_id', $meeting->id)->where('said_at', '<=', TeamMetrics::sql(now()))->orderByDesc('seq')->first();

        return [
            'id' => $meeting->id, 'team' => $meeting->supervisor_id, 'kind' => $meeting->kind, 'title' => MeetingContract::title($meeting->kind),
            'participants' => $meeting->participants, 'startedAt' => $meeting->started_at?->toIso8601String(),
            'current' => $current !== null ? ['kind' => $current->kind, 'speaker' => $current->agent_id, 'to' => $current->to_agent_id, 'text' => $current->text] : null,
        ];
    }

    /**
     * Números de hoje de cada atendente (guardados por 30 s: a tela consulta a cada poucos segundos).
     *
     * @param  Collection<string, Agent>  $agents
     * @return array<string, array<string, mixed>>
     */
    private function today(Collection $agents): array
    {
        $start = now()->setTimezone((string) config('ane.team.timezone'))->startOfDay()->utc();

        return Cache::remember('ane:escritorio:hoje:'.$this->tenants->id().':'.$start->getTimestamp(), 30, function () use ($agents, $start): array {
            $facts = $this->metrics->load($start, now());

            return $agents->where('kind', Agent::KIND_SERVICE)->map(fn (Agent $a) => array_intersect_key($facts->metrics([$a->id => $a->key]),
                array_flip(['conversas', 'vendas', 'nota_media', 'tme_s'])))->all();
        });
    }

    /**
     * O que acabou de acontecer.
     *
     * @param  Collection<string, Agent>  $agents
     * @return list<array<string, mixed>>
     */
    private function feed(Collection $agents): array
    {
        $byKey = $agents->keyBy('key');
        $since = now()->subHours(12);
        $items = [];
        foreach (Execution::query()->where('dry_run', false)->whereIn('status', [Execution::OK, Execution::FAILED])->where('started_at', '>=', $since)->orderByDesc('started_at')->limit(10)->get() as $e) {
            $agent = $byKey->get((string) $e->final_agent_key);
            if ($agent !== null) {
                $items[] = ['at' => ($e->finished_at ?? $e->started_at)->toIso8601String(), 'agent' => $agent->id, 'text' => $e->status === Execution::OK ? 'respondeu um cliente' : 'teve uma falha ao responder', 'path' => 'execucoes/'.$e->id];
            }
        }
        foreach (SupervisionReview::query()->where('status', SupervisionReview::OK)->where('created_at', '>=', $since)->orderByDesc('created_at')->limit(10)->get() as $r) {
            if ($agents->has($r->supervisor_id)) {
                $items[] = ['at' => $r->created_at->toIso8601String(), 'agent' => $r->supervisor_id, 'text' => "revisou uma resposta: nota {$r->score}".($r->verdict === 'grave' ? ' (erro grave)' : ''),
                    'path' => $r->execution_id !== null ? 'execucoes/'.$r->execution_id : 'supervisao'];
            }
        }
        foreach (TeamMeeting::query()->where('status', TeamMeeting::DONE)->where('started_at', '>=', $since)->where('finished_at', '<=', now())->orderByDesc('started_at')->limit(5)->get() as $m) {
            $items[] = ['at' => $m->finished_at?->toIso8601String(), 'agent' => $m->lead_agent_id, 'text' => 'encerrou a reunião: '.MeetingContract::title($m->kind), 'path' => 'reunioes/'.$m->id];
        }
        usort($items, fn (array $a, array $b) => strcmp((string) $b['at'], (string) $a['at']));

        return array_slice($items, 0, 12);
    }
}
