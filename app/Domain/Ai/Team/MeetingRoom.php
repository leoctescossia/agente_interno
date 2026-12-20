<?php

namespace App\Domain\Ai\Team;

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Agents\Models\AgentVersion;
use App\Domain\Ai\Chat\ChatCallContext;
use App\Domain\Ai\Chat\ChatGateway;
use App\Domain\Ai\Chat\ChatMessage;
use App\Domain\Ai\Chat\ChatRequest;
use App\Domain\Ai\Management\Models\ManagementProposal;
use App\Domain\Ai\Management\ProposalFactory;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Ai\Supervision\Models\AgentFeedback;
use App\Domain\Ai\Supervision\Models\SupervisionReview;
use App\Domain\Ai\Team\Models\TeamGoal;
use App\Domain\Ai\Team\Models\TeamMeeting;
use App\Domain\Ai\Team\Models\TeamMeetingEntry;
use App\Domain\Ai\Workflows\WorkflowRepository;
use App\Domain\Llm\LlmException;
use App\Domain\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Faz uma reunião de equipe acontecer (D-148). O sistema traz os números e confere as metas; quem conduz
 * fala, elogia, cobra e combina. A reunião não ocupa ninguém: se um cliente chamar, o agente atende.
 *
 * As falas ficam gravadas com a hora em que aparecem na tela, em ritmo de conversa. O que foi decidido
 * (combinados, metas, propostas) vale assim que a reunião é gravada.
 */
final class MeetingRoom
{
    private const MAX_REVIEWS = 12;

    public function __construct(
        private readonly TenantContext $tenants,
        private readonly TeamMetrics $metrics,
        private readonly GoalKeeper $goals,
        private readonly ChatGateway $gateway,
        private readonly WorkflowRepository $workflows,
        private readonly Wellbeing $wellbeing,
    ) {}

    /** Abre a reunião; null se ela já existe (a agenda roda a cada minuto). */
    public function open(Team $team, string $kind, Carbon $at, Carbon $start, Carbon $end, string $status = TeamMeeting::RUNNING, ?string $request = null, ?string $by = null): ?TeamMeeting
    {
        $id = (string) Str::uuid7();
        $now = TeamMetrics::sql(now());
        $created = TeamMeeting::query()->insertOrIgnore([
            'id' => $id, 'tenant_id' => $this->tenants->id(), 'supervisor_id' => $team->id(), 'manager_id' => $team->manager?->id, 'lead_agent_id' => $team->lead($kind)->id,
            'kind' => $kind, 'status' => $status, 'scheduled_for' => TeamMetrics::sql($at), 'started_at' => $status === TeamMeeting::RUNNING ? $now : null, 'period_start' => TeamMetrics::sql($start), 'period_end' => TeamMetrics::sql($end),
            'participants' => json_encode($team->participants($kind)), 'request' => $request, 'requested_by' => $by, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return $created > 0 ? TeamMeeting::query()->findOrFail($id) : null;
    }

    public function hold(TeamMeeting $meeting): TeamMeeting
    {
        $team = (new TeamRoster)->find($meeting->supervisor_id);
        if ($team === null) {
            return $this->fail($meeting, 'A equipe não existe mais (supervisor arquivado ou sem versão publicada).');
        }
        $now = now();
        $settled = $this->goals->settle($team, $meeting->kind, $now);
        $progress = $this->goals->progress($team, $now);

        $length = $meeting->period_start->diffInSeconds($meeting->period_end);
        $facts = $this->metrics->load($meeting->period_start, $meeting->period_end);
        $before = $this->metrics->load($meeting->period_start->copy()->subSeconds((int) $length), $meeting->period_start);
        $keys = TeamMetrics::keys($team->agents);
        $numbers = ['equipe' => $facts->metrics($keys), 'anterior' => $before->metrics($keys), 'agentes' => []];
        foreach ($team->agents as $agent) {
            $numbers['agentes'][$agent->key] = $facts->metrics([$agent->id => $agent->key]);
        }
        $meeting->fill(['metrics' => $numbers, 'participants' => $team->participants($meeting->kind)])->save();

        // Os fatos primeiro: números de cada agente e as metas conferidas pelo sistema.
        $lines = [];
        foreach ($team->agents as $agent) {
            $lines[] = ['kind' => 'numeros', 'to_agent_id' => $agent->id, 'text' => self::summary($agent->name, $numbers['agentes'][$agent->key])];
        }
        foreach ($settled as $goal) {
            $lines[] = ['kind' => 'cobranca', 'to_agent_id' => $goal->agent_id, 'ref_id' => $goal->id, 'topic' => $goal->status, 'text' => self::verdict($goal)];
        }

        if ($numbers['equipe']['conversas'] + $numbers['equipe']['revisoes'] === 0 && $meeting->kind !== TeamMeeting::AD_HOC) {
            $this->say($meeting, [['kind' => 'sistema', 'text' => 'Nenhum atendimento no período: a equipe ficou nas PAs e a reunião foi só registrada, sem chamar a IA.'],
                ...array_values(array_filter($lines, fn (array $l) => $l['kind'] === 'cobranca'))], 0);
            $meeting->fill(['status' => TeamMeeting::IDLE, 'finished_at' => $now])->save();

            return $meeting;
        }
        $this->say($meeting, $lines);

        try {
            $guidance = $this->guidance($team);
            $brief = $this->brief($meeting, $team, $numbers, $settled, $progress, $guidance['linhas']);
            $leadIsManager = $meeting->lead_agent_id !== $team->supervisor->id;
            if ($leadIsManager) {
                $speeches = $this->ask($meeting, $team->supervisor, MeetingContract::reportInstructions($meeting->kind), $brief, MeetingContract::reportSchema(),
                    fn (?array $json) => MeetingContract::parseSpeeches($json, 4));
                $this->say($meeting, array_map(fn (array $f) => ['kind' => 'fala', 'agent_id' => $team->supervisor->id, 'topic' => $f['assunto'], 'text' => $f['texto']], $speeches));
                $brief .= "\n\n# O que o supervisor {$team->supervisor->name} acabou de dizer na reunião\n".implode("\n", array_map(fn (array $f) => "- {$f['texto']}", $speeches));
            }
            $this->conduct($meeting, $team, $leadIsManager, $brief, $numbers, $guidance['refs']);
        } catch (LlmException $e) {
            return $this->fail($meeting, $e->getMessage());
        }

        return $meeting;
    }

    public function fail(TeamMeeting $meeting, string $error): TeamMeeting
    {
        $meeting->fill(['status' => TeamMeeting::FAILED, 'error' => mb_substr($error, 0, 2000), 'finished_at' => now()])->save();

        return $meeting;
    }

    /**
     * @param  array<string, mixed>  $numbers
     * @param  array<string, list<string>>  $guidance  referência → ids das orientações
     */
    private function conduct(TeamMeeting $meeting, Team $team, bool $leadIsManager, string $brief, array $numbers, array $guidance): void
    {
        $lead = $leadIsManager && $team->manager !== null ? $team->manager : $team->supervisor;
        $goalEnd = MeetingCalendar::goalEnd($meeting->kind, $meeting->scheduled_for);
        $people = $team->agents->keyBy('key')->when($leadIsManager, fn (Collection $c) => $c->put($team->supervisor->key, $team->supervisor));
        $names = array_values(array_map(strval(...), $people->keys()->all()));
        $service = array_values(TeamMetrics::keys($team->agents));
        $settings = Agent::supervisionSettings($lead->publishedVersion->settings ?? []);
        $permissions = match (true) {
            $leadIsManager => MeetingContract::permissions($settings['permissoes']),
            (bool) ($lead->publishedVersion->settings['sugerir_modelo'] ?? false) => [ManagementProposal::MODEL], // D-150
            default => [],
        };
        $refs = [];
        if (in_array('modelo', $permissions, true)) {
            foreach (ProviderModel::query()->with('connection')->where('enabled', true)->orderBy('label')->get()->values() as $i => $model) {
                $refs['m'.($i + 1)] = $model;
            }
        }
        $params = $this->workflows->parameters($this->workflows->activeVersion())->values;

        $output = $this->ask($meeting, $lead, MeetingContract::instructions($meeting->kind, $leadIsManager, $goalEnd !== null, $permissions),
            $brief.($permissions !== [] ? "\n\n".$this->proposalBrief($team, $permissions, $refs, $params) : ''),
            MeetingContract::schema($names, $service, $permissions, array_keys($guidance)),
            fn (?array $json) => MeetingContract::parse($json, $names, $service, $goalEnd !== null));

        DB::transaction(function () use ($meeting, $team, $lead, $people, $output, $goalEnd, $permissions, $refs, $params, $numbers, $leadIsManager, $guidance): void {
            $now = now();
            $by = ['agent_id' => $lead->id];
            $closing = count($output['falas']) > 1 && end($output['falas'])['assunto'] === 'encerramento' ? array_pop($output['falas']) : null;
            $speech = fn (array $f) => ['kind' => 'fala', ...$by, 'topic' => $f['assunto'], 'text' => $f['texto']];
            $lines = array_map($speech, $output['falas']);

            foreach ($output['retornos'] as $item) {
                // Dito na reunião e guardado no histórico; o que muda o comportamento é o combinado (e a bronca da revisão, que já vale).
                $feedback = AgentFeedback::create(['agent_id' => $people[$item['para']]->id, 'from_agent_id' => $lead->id, 'meeting_id' => $meeting->id,
                    'kind' => $item['tipo'], 'text' => $item['texto'], 'active' => false]);
                $lines[] = ['kind' => $item['tipo'] === 'sugestao' ? 'fala' : $item['tipo'], ...$by, 'to_agent_id' => $feedback->agent_id, 'text' => $item['texto'], 'ref_id' => $feedback->id];
            }

            // Os combinados desta reunião tomam o lugar dos da anterior.
            AgentFeedback::query()->where('active', true)->whereIn('agent_id', $people->pluck('id'))
                ->whereIn('meeting_id', TeamMeeting::query()->select('id')->where('supervisor_id', $team->id()))->update(['active' => false, 'archived_by' => 'reuniao:'.$meeting->kind]);
            foreach ($output['combinados'] as $item) {
                $feedback = AgentFeedback::create(['agent_id' => $people[$item['para']]->id, 'from_agent_id' => $lead->id, 'meeting_id' => $meeting->id, 'kind' => 'sugestao', 'text' => $item['texto']]);
                $lines[] = ['kind' => 'combinado', ...$by, 'to_agent_id' => $feedback->agent_id, 'text' => $item['texto'], 'ref_id' => $feedback->id];
            }

            foreach ($output['arquivar'] as $ref => $reason) {
                $items = AgentFeedback::query()->whereIn('id', $guidance[$ref] ?? [])->where('active', true)->with('agent')->get();
                if ($items->isEmpty()) {
                    continue;
                }
                AgentFeedback::query()->whereIn('id', $items->modelKeys())->update(['active' => false, 'archived_by' => 'reuniao:'.$meeting->kind]);
                $what = $items->count() === 1 ? 'orientação arquivada: "'.mb_strimwidth($items[0]->text, 0, 160, '…').'"' : $items->count().' orientações antigas arquivadas.';
                $lines[] = ['kind' => 'sistema', 'to_agent_id' => $items[0]->agent_id, 'text' => "{$items[0]->agent->name}: $what".($reason !== '' ? " Motivo: $reason" : '')];
            }

            foreach ($output['metas'] as $item) {
                $baseline = $numbers['agentes'][$item['para']][$item['indicador']] ?? null;
                if ($baseline === null || $goalEnd === null) {
                    continue; // sem ponto de partida não há como cobrar
                }
                $goal = $this->goals->set($meeting, $people[$item['para']], $item, (float) $baseline, $now, $goalEnd);
                $lines[] = ['kind' => 'meta', ...$by, 'to_agent_id' => $goal->agent_id, 'ref_id' => $goal->id,
                    'text' => $goal->label().' (hoje está em '.TeamGoal::format($goal->metric, $goal->baseline).').'.($item['motivo'] !== '' ? ' '.$item['motivo'] : '')];
            }

            foreach ($permissions !== [] ? $output['propostas'] : [] as $item) {
                $proposal = ProposalFactory::make($item, $permissions, $team->agents->keyBy('key'), $refs, $params, $lead->id);
                if (is_string($proposal) || $this->alreadyPending($proposal)) {
                    continue;
                }
                if (! $leadIsManager && $meeting->request === null && self::tooSoon($proposal)) {
                    continue;
                }
                $saved = ManagementProposal::create([...$proposal, 'manager_id' => $lead->id, 'meeting_id' => $meeting->id]);
                $lines[] = ['kind' => 'proposta', ...$by, 'to_agent_id' => $saved->target_agent_id, 'text' => $saved->title.': '.$saved->rationale, 'ref_id' => $saved->id];
            }
            if ($closing !== null) {
                $lines[] = $speech($closing);
            }

            $end = $this->say($meeting, $lines);
            $meeting->fill(['status' => TeamMeeting::DONE, 'minutes' => $output['ata'], 'finished_at' => $end])->save();
        });
    }

    /**
     * Grava as falas, cada uma com a hora em que aparece; devolve quando a última termina.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private function say(TeamMeeting $meeting, array $lines, ?int $pace = null): Carbon
    {
        $pace ??= (int) config('ane.team.speech_s');
        $last = TeamMeetingEntry::query()->where('meeting_id', $meeting->id)->orderByDesc('seq')->first();
        $at = $last !== null && $last->said_at->copy()->addSeconds($pace)->isFuture() ? $last->said_at->copy()->addSeconds($pace) : now();
        $seq = $last->seq ?? 0;
        foreach ($lines as $line) {
            TeamMeetingEntry::create(['meeting_id' => $meeting->id, 'seq' => ++$seq, 'said_at' => $at, ...$line]);
            $at = $at->copy()->addSeconds($pace);
        }

        return $at;
    }

    /**
     * @template T of array
     *
     * @param  array<string, mixed>  $schema
     * @param  Closure(array<string, mixed>|null): (T|string)  $parse
     * @return T
     *
     * @throws LlmException
     */
    private function ask(TeamMeeting $meeting, Agent $speaker, string $instructions, string $brief, array $schema, Closure $parse): array
    {
        /** @var AgentVersion $version */
        $version = $speaker->publishedVersion;
        $models = ProviderModel::query()->with('connection')->where('enabled', true)->whereIn('id', array_filter([$version->provider_model_id, $version->fallback_model_id]))->get()
            ->sortBy(fn (ProviderModel $m) => $m->id === $version->provider_model_id ? 0 : 1)->values();
        $error = new LlmException("O modelo de {$speaker->name} não está habilitado.", retryable: false);
        foreach ($models as $model) {
            $request = new ChatRequest(
                system: trim($version->prompt)."\n\n".$instructions,
                messages: [ChatMessage::user($brief)],
                outputSchema: $schema,
                schemaName: 'reuniao',
                effort: ! $model->caps()->effort ? null : match ($version->effort) {
                    'low' => 'low', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max', default => 'medium',
                },
                showReasoning: false,
                maxOutputTokens: max(6000, $version->max_output_tokens),
                cacheKey: 'reuniao:'.$version->id,
            );
            try {
                for ($attempt = 0; $attempt < 2; $attempt++) {
                    $result = $this->gateway->chat($model, $request, new ChatCallContext('reuniao:'.$speaker->key, 'reuniao'));
                    $meeting->cost_micros = (int) $meeting->cost_micros + (int) $result->costMicros;
                    $meeting->latency_ms = (int) $meeting->latency_ms + $result->latencyMs;
                    $meeting->model_label = $model->label;
                    $meeting->save();
                    $parsed = $parse($result->json());
                    if (is_array($parsed)) {
                        return $parsed;
                    }
                    $error = new LlmException("{$speaker->name} não seguiu o formato: $parsed", retryable: false, invalidOutput: true);
                    $request = $request->withMessages([...$request->messages, $result->asMessage(), ChatMessage::user("Sua resposta não seguiu o formato: $parsed Responda de novo, só com o objeto JSON.")]);
                }
            } catch (LlmException $e) {
                $error = $e; // tenta a contingência do agente, se houver
            }
        }

        throw $error;
    }

    /** @param array<string, mixed> $proposal */
    private function alreadyPending(array $proposal): bool
    {
        return ManagementProposal::query()->where('status', ManagementProposal::PENDING)->where('kind', $proposal['kind'])->where('target_agent_id', $proposal['target_agent_id'])
            ->when($proposal['kind'] === ManagementProposal::PARAMETER, fn ($q) => $q->where('payload->parametro', $proposal['payload']['parametro']))
            ->when(in_array($proposal['kind'], [ManagementProposal::KNOWLEDGE, ManagementProposal::FLOW], true), fn ($q) => $q->where('title', $proposal['title']))
            ->exists();
    }

    /**
     * O supervisor não insiste: o mesmo modelo recusado espera 30 dias, e uma troca feita ganha 3 dias
     * para mostrar resultado. Numa reunião pedida por uma pessoa isso não vale.
     *
     * @param  array<string, mixed>  $proposal
     */
    private static function tooSoon(array $proposal): bool
    {
        $same = fn () => ManagementProposal::query()->where('kind', ManagementProposal::MODEL)->where('target_agent_id', $proposal['target_agent_id']);

        return $same()->where('status', ManagementProposal::REJECTED)->where('decided_at', '>=', now()->subDays(30))->where('payload->provider_model_id', $proposal['payload']['provider_model_id'])->exists()
            || $same()->where('status', ManagementProposal::APPLIED)->where('decided_at', '>=', now()->subDays(3))->exists();
    }

    /**
     * @param  array<string, mixed>  $numbers
     * @param  Collection<int, TeamGoal>  $settled
     * @param  Collection<int, TeamGoal>  $progress
     * @param  list<string>  $guidance
     */
    private function brief(TeamMeeting $meeting, Team $team, array $numbers, Collection $settled, Collection $progress, array $guidance): string
    {
        $tz = (string) config('ane.team.timezone');
        $when = fn (Carbon $c) => $c->copy()->setTimezone($tz)->format('d/m H:i');
        $out = ['# '.$team->name().', '.$when(now()).' (horário de Brasília)', "Período analisado: de {$when($meeting->period_start)} a {$when($meeting->period_end)}."];
        if ($meeting->request !== null) {
            $out = [...$out, '', '# Pauta pedida pela pessoa responsável', $meeting->request];
        }
        $out = [...$out, '', '# Quem está na reunião', "- {$team->supervisor->name} (`{$team->supervisor->key}`), supervisor"];
        foreach ($team->agents as $agent) {
            $out[] = "- {$agent->name} (`{$agent->key}`), atendimento: {$agent->role}";
        }

        $json = fn (array $m) => (string) json_encode($m, JSON_UNESCAPED_UNICODE);
        $out = [...$out, '', '# Índices (tempos em segundos, custo em milionésimos de dólar; null = sem dados)',
            'Equipe no período: '.$json($numbers['equipe']), 'Equipe no período anterior, de mesma duração: '.$json($numbers['anterior'])];
        foreach ($team->agents as $agent) {
            $out[] = "{$agent->name}: ".$json(array_diff_key($numbers['agentes'][$agent->key], ['funil' => 1, 'motivos_perda' => 1]));
        }

        $people = collect([$team->supervisor->id => $team->supervisor])->union($team->agents);
        $out = [...$out, '', '# Bem-estar nas últimas 24 horas (0 a 100; em sobrecarga e delírio, mais é pior)'];
        foreach ($this->wellbeing->now($people) as $id => $mood) {
            foreach ($mood['niveis'] as $key => $level) {
                $why = implode('; ', array_map(fn (array $p) => "{$p['label']}: {$p['valor']}", $level['partes']));
                $out[] = "- {$people[$id]->name}, $key: ".($level['valor'] === null ? 'sem dados suficientes' : "{$level['valor']} ($why)");
            }
        }

        $out = [...$out, '', '# Metas que venceram (conferidas pelo sistema)', ...($settled->isEmpty() ? ['(nenhuma)'] : $settled->map(fn (TeamGoal $g) => '- '.self::verdict($g))->all())];
        if ($progress->isNotEmpty()) {
            $out = [...$out, '', '# Metas em andamento (resultado parcial)'];
            foreach ($progress as $g) {
                $out[] = "- {$g->agent->name}: {$g->label()}, até {$when($g->ends_at)}; agora em ".TeamGoal::format($g->metric, $g->result);
            }
        }

        $reviews = SupervisionReview::query()->where('supervisor_id', $team->id())->where('status', SupervisionReview::OK)->whereBetween('created_at', [TeamMetrics::sql($meeting->period_start), TeamMetrics::sql($meeting->period_end)])
            ->with('feedbacks.agent')->orderByRaw("CASE verdict WHEN 'grave' THEN 0 WHEN 'ajustar' THEN 1 ELSE 2 END")->orderByDesc('created_at')->get();
        $chosen = $reviews->where('verdict', '!=', 'ok')->take(self::MAX_REVIEWS)->concat($reviews->where('verdict', 'ok')->take(4));
        $out = [...$out, '', "# Revisões do supervisor no período ({$reviews->count()}; as mais graves e algumas boas)", ...($chosen->isEmpty() ? ['(nenhuma)'] : [])];
        foreach ($chosen as $review) {
            $out[] = "- [{$when($review->created_at)}] {$review->verdict}, nota {$review->score}: ".mb_substr((string) $review->summary, 0, 600);
            foreach ($review->feedbacks as $f) {
                $out[] = "  · para {$f->agent->name} ({$f->kind}): ".mb_substr($f->text, 0, 400);
            }
        }

        $people = [$team->supervisor->id, ...$team->agents->keys()->all()];
        $agreed = AgentFeedback::query()->whereIn('agent_id', $people)->where('active', true)->whereNotNull('meeting_id')->whereIn('kind', AgentFeedback::GUIDING)->with('agent')->latest()->limit(30)->get();
        $out = [...$out, '', '# Combinados da última reunião (vencem agora: repita em `combinados` só o que ainda precisa valer)',
            ...($agreed->map(fn (AgentFeedback $f) => "- {$f->agent->name}: {$f->text}")->values()->all() ?: ['(nenhum)']),
            '', '# Orientações que já valem (não repita; a referência serve para `arquivar`)', ...($guidance ?: ['(nenhuma)'])];

        $last = TeamMeeting::query()->where('supervisor_id', $team->id())->where('status', TeamMeeting::DONE)->whereKeyNot($meeting->id)->orderByDesc('scheduled_for')->first();
        if ($last !== null) {
            $out = [...$out, '', '# Ata da última reunião ('.MeetingContract::title($last->kind).', '.$when($last->scheduled_for).')', mb_substr((string) $last->minutes, 0, 4000)];
        }

        return implode("\n", $out);
    }

    /**
     * Orientações das revisões que ainda valem. O agente lê só as mais recentes: as outras viram uma
     * referência só, porque voltariam a ser lidas quando as da frente saíssem.
     *
     * @return array{linhas: list<string>, refs: array<string, list<string>>}
     */
    private function guidance(Team $team): array
    {
        $lines = $refs = [];
        $people = [$team->supervisor->id, ...$team->agents->keys()->all()];
        $all = AgentFeedback::query()->whereIn('agent_id', $people)->where('active', true)->whereIn('kind', AgentFeedback::GUIDING)->with(['agent', 'fromAgent'])->orderByDesc('created_at')->get();
        foreach ($all->groupBy('agent_id') as $items) {
            $name = $items[0]->agent->name;
            [$read, $old] = [$items->take(AgentFeedback::IN_CONTEXT)->whereNull('meeting_id'), $items->skip(AgentFeedback::IN_CONTEXT)->whereNull('meeting_id')];
            foreach ($read as $f) {
                $ref = 'o'.(count($refs) + 1);
                $refs[$ref] = [$f->id];
                $lines[] = "- `$ref` $name ({$f->kind}, de {$f->fromAgent->name}): ".mb_substr($f->text, 0, 400);
            }
            if ($old->isNotEmpty()) {
                $ref = 'o'.(count($refs) + 1);
                $refs[$ref] = array_values($old->modelKeys());
                $lines[] = "- `$ref` $name: {$old->count()} orientações mais antigas, que ele não lê hoje e que voltam a valer se as de cima saírem. As mais recentes delas: "
                    .$old->take(5)->map(fn (AgentFeedback $f) => '"'.mb_strimwidth($f->text, 0, 160, '…').'"')->implode('; ');
            }
        }

        return ['linhas' => $lines, 'refs' => $refs];
    }

    /**
     * @param  list<string>  $permissions
     * @param  array<string, ProviderModel>  $refs
     * @param  array<string, mixed>  $params
     */
    private function proposalBrief(Team $team, array $permissions, array $refs, array $params): string
    {
        $out = ['# Material para propostas'];
        if (in_array(ManagementProposal::MODEL, $permissions, true)) {
            $week = $this->metrics->load(now()->subDays(7), now());
            foreach ($team->agents as $agent) {
                $version = $agent->publishedVersion;
                $ref = fn (?string $id) => $id === null ? 'nenhum' : (array_search($id, array_map(fn (ProviderModel $m) => $m->id, $refs), true) ?: 'desabilitado');
                $m = array_intersect_key($week->metrics([$agent->id => $agent->key]), array_flip(['conversas', 'nota_media', 'graves_pct', 'conversao_pct', 'tme_s', 'custo_micros']));
                $out[] = "- {$agent->name} (`{$agent->key}`) usa hoje `{$ref($version?->provider_model_id)}`, contingência `{$ref($version?->fallback_model_id)}`. Últimos 7 dias: ".json_encode($m);
            }
        }
        foreach ($refs as $ref => $model) {
            $price = $model->hasPrice() ? sprintf('US$ %.2f / %.2f por milhão (entrada/saída)', $model->input_per_mtok_micros / 1e6, $model->output_per_mtok_micros / 1e6) : 'sem preço';
            $caps = implode(', ', array_keys(array_filter($model->capabilities)));
            $out[] = "- modelo `$ref`: {$model->label} ({$model->connection->name}), $price; $caps";
        }
        foreach (in_array('parametro', $permissions, true) ? ManagementProposal::PARAMETERS : [] as $key) {
            $out[] = "- parâmetro `$key` = ".json_encode($params[$key] ?? null);
        }
        foreach (ManagementProposal::query()->whereIn('status', [ManagementProposal::PENDING, ManagementProposal::REJECTED, ManagementProposal::APPLIED])->where('created_at', '>=', now()->subDays(30))->latest()->limit(15)->get() as $p) {
            $out[] = "- proposta {$p->status} (não repita): {$p->title}".($p->decision_note !== null ? " — {$p->decision_note}" : '');
        }

        return implode("\n", $out);
    }

    /** @param array<string, mixed> $m */
    private static function summary(string $name, array $m): string
    {
        if ($m['conversas'] === 0) {
            return "$name: nenhum atendimento no período.";
        }
        $parts = [$m['conversas'].' '.($m['conversas'] === 1 ? 'conversa' : 'conversas'), $m['vendas'].' '.($m['vendas'] === 1 ? 'venda' : 'vendas').' ('.TeamGoal::format('conversao_pct', $m['conversao_pct']).')'];
        foreach (['nota_media' => 'nota', 'graves_pct' => 'erros graves', 'tme_s' => 'espera', 'csat_pct' => 'CSAT'] as $key => $label) {
            $parts[] = "$label ".TeamGoal::format($key, $m[$key]);
        }

        return "$name: ".implode(', ', $parts).'.';
    }

    private static function verdict(TeamGoal $goal): string
    {
        $result = TeamGoal::format($goal->metric, $goal->result);

        return "{$goal->agent->name}: meta {$goal->label()}. ".match ($goal->status) {
            TeamGoal::MET => "Fez $result: atingida.",
            TeamGoal::MISSED => "Fez $result: não atingida.",
            default => 'Poucos dados no período para cobrar.',
        };
    }
}
