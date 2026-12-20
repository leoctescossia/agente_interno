<?php

use App\Domain\Ai\Agents\AgentService;
use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Chat\ChatResult;
use App\Domain\Ai\Chat\ChatUsage;
use App\Domain\Ai\Management\Models\ManagementProposal;
use App\Domain\Ai\Management\ProposalService;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Ai\Runtime\Models\Execution;
use App\Domain\Ai\Supervision\Models\AgentFeedback;
use App\Domain\Ai\Supervision\Models\SupervisionReview;
use App\Domain\Ai\Team\AgentPresence;
use App\Domain\Ai\Team\DeliriumDoctor;
use App\Domain\Ai\Team\DeliriumWatch;
use App\Domain\Ai\Team\MeetingCalendar;
use App\Domain\Ai\Team\MeetingRoom;
use App\Domain\Ai\Team\MeetingScheduler;
use App\Domain\Ai\Team\Models\AgentAlert;
use App\Domain\Ai\Team\Models\SatisfactionSurvey;
use App\Domain\Ai\Team\Models\TeamGoal;
use App\Domain\Ai\Team\Models\TeamMeeting;
use App\Domain\Ai\Team\OfficeState;
use App\Domain\Ai\Team\Satisfaction;
use App\Domain\Ai\Team\TeamMetrics;
use App\Domain\Ai\Team\TeamRanking;
use App\Domain\Ai\Team\TeamRoster;
use App\Domain\Ai\Team\TeamSettings;
use App\Domain\Ai\Team\Wellbeing;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Conversation\Turn\TurnOrchestrator;
use App\Domain\Llm\Models\LlmCall;
use App\Domain\Panel\Role;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\DeliriumAnalysisJob;
use App\Jobs\TeamMeetingJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\AgentFlow;
use Tests\Support\Panel;

/** @param array<string, mixed> $data */
function meetingJson(array $data): ChatResult
{
    return new ChatResult((string) json_encode($data, JSON_UNESCAPED_UNICODE), '', [], new ChatUsage(input: 3000, output: 600), ChatResult::STOP_END, 'fake-1');
}

/** @param array<string, mixed> $over */
function meetingOutput(array $over = []): ChatResult
{
    return meetingJson([
        'falas' => [['assunto' => 'abertura', 'texto' => 'Bom dia, equipe.'], ['assunto' => 'problema', 'texto' => 'Erramos o prazo.'], ['assunto' => 'encerramento', 'texto' => 'Bom trabalho.']],
        'retornos' => [['para' => 'clara', 'tipo' => 'elogio', 'texto' => 'Ótimo acolhimento.'], ['para' => 'clara', 'tipo' => 'bronca', 'texto' => 'Prazo errado de novo.'], ['para' => 'fantasma', 'tipo' => 'bronca', 'texto' => 'x']],
        'combinados' => [['para' => 'clara', 'texto' => 'Conferir o prazo na base antes de responder.']],
        'metas' => [['para' => 'clara', 'indicador' => 'nota_media', 'alvo' => 8.5, 'motivo' => 'Subir a qualidade.'], ['para' => 'clara', 'indicador' => 'csat_pct', 'alvo' => 90, 'motivo' => 'sem dado atual'],
            ['para' => 'clara', 'indicador' => 'nota_media', 'alvo' => 99, 'motivo' => 'fora do limite']],
        'ata' => "## Resultado\nPrazo errado.",
        ...$over,
    ]);
}

beforeEach(function () {
    ['key' => $this->key, 'tenant' => $this->tenant] = $this->makeClient();
    $this->as = fn (Closure $fn) => $this->asTenant($this->tenant->fresh(), $fn);
    $stages = function (array $graph): array {
        $graph['stages'] = [['key' => 'inicio', 'label' => 'Início', 'description' => ''], ['key' => 'fatura', 'label' => 'Fatura', 'description' => ''],
            ['key' => 'concluido', 'label' => 'Concluído', 'description' => ''], ['key' => 'encerrado', 'label' => 'Encerrado', 'description' => '']];

        return $graph;
    };
    $this->flow = ($this->as)(fn () => AgentFlow::make($stages, ['clara' => ['name' => 'Clara']]));
    $this->clara = $this->flow->agents['clara'];
    ($this->as)(function () {
        $service = app(AgentService::class);
        $make = function (string $key, array $settings) use ($service): Agent {
            $agent = $service->create(['key' => $key, 'name' => ucfirst($key), 'kind' => Agent::KIND_SUPERVISION, 'role' => ucfirst($key), 'prompt' => "Você é $key.",
                'provider_model_id' => $this->flow->model->id, 'settings' => $settings]);
            $service->publish($agent, 'teste');

            return $agent->fresh();
        };
        $this->marta = $make('marta', ['supervisiona' => [$this->clara->id]]);
        $this->paulo = $make('paulo', ['nivel' => 'gerente', 'supervisiona' => [$this->marta->id], 'permissoes' => ['prompt', 'conhecimento']]);
    });

    // Uma conversa com um turno por etapa informada; devolve a conversa.
    $this->talk = fn (array $etapas, Carbon $at, int $wait = 10, string $conta = 'conta1') => ($this->as)(function () use ($etapas, $at, $wait, $conta) {
        $conversation = Conversation::create(['conversation_key' => $conta.':'.Str::random(10)]);
        $conversation->forceFill(['last_inbound_at' => $at])->save();
        foreach ($etapas as $i => $etapa) {
            $from = $at->copy()->addMinutes($i);
            $turn = Turn::create(['conversation_id' => $conversation->id, 'status' => 'committed', 'input_from_seq' => $i + 1, 'input_to_seq' => $i + 1, 'first_message_at' => $from, 'last_message_at' => $from,
                'debounce_deadline' => $from, 'finished_at' => $from->copy()->addSeconds($wait)]);
            $execution = Execution::create(['conversation_id' => $conversation->id, 'turn_id' => $turn->id, 'status' => 'ok', 'etapa' => $etapa, 'final_agent_key' => 'clara', 'started_at' => $from, 'finished_at' => $from->copy()->addSeconds($wait)]);
            Message::create(['conversation_id' => $conversation->id, 'turn_id' => $turn->id, 'seq' => $i + 1, 'direction' => 'in', 'role' => 'cliente', 'content' => 'oi', 'received_at' => $from]);
        }
        $this->lastExecution = $execution ?? null;

        return $conversation;
    });
    $this->review = fn (string $verdict, int $score) => ($this->as)(fn () => SupervisionReview::create(['supervisor_id' => $this->marta->id, 'supervisor_version_id' => $this->marta->published_version_id,
        'conversation_id' => $this->lastExecution->conversation_id, 'execution_id' => $this->lastExecution->id, 'status' => 'ok', 'verdict' => $verdict, 'score' => $score, 'summary' => 'Prazo errado.']));
});

it('índices: espera, conversão, funil, perda, abandono, retorno do cliente e simulador', function () {
    $now = now();
    ($this->talk)(['inicio', 'fatura', 'concluido'], $now->copy()->subHours(30), 20);
    ($this->review)('ok', 9);
    $voltou = ($this->talk)(['inicio', 'encerrado'], $now->copy()->subDays(3), 10);
    ($this->review)('grave', 3);
    ($this->as)(fn () => Message::create(['conversation_id' => $voltou->id, 'seq' => 9, 'direction' => 'in', 'role' => 'cliente', 'content' => 'voltei', 'received_at' => $now->copy()->subDays(2)]));
    ($this->talk)(['inicio', 'fatura'], $now->copy()->subDays(2), 10);
    ($this->talk)(['inicio'], $now->copy()->subHour(), 10, 'simulador');

    ($this->as)(function () use ($now) {
        $m = app(TeamMetrics::class)->load($now->copy()->subDays(7), now())->metrics([$this->clara->id => 'clara']);
        expect($m['conversas'])->toBe(3)->and($m['vendas'])->toBe(1)->and($m['conversao_pct'])->toBe(33.3)
            ->and($m['tme_s'])->toBe(14.3)->and($m['nota_media'])->toBe(6.0)->and($m['graves_pct'])->toBe(50.0)
            ->and($m['perdas'])->toBe(1)->and($m['motivos_perda'])->toBe(['Motivo não registrado' => 1])
            ->and($m['abandonos'])->toBe(1)->and($m['fcr_pct'])->toBe(50.0)
            ->and(array_column($m['funil'], 'total', 'key'))->toBe(['inicio' => 3, 'fatura' => 2, 'concluido' => 1])
            ->and($m['csat_pct'])->toBeNull()->and($m['custo_venda_micros'])->toBe(0);
        // Duas conversas de 2 turnos (70 s) e uma de 3 (140 s): tempo ativo, com as pausas curtas.
        expect($m['tma_s'])->toBe(93.3);

        TeamSettings::save($this->tenant, [TeamSettings::SIMULATOR => true]);
    });
    ($this->as)(fn () => expect(app(TeamMetrics::class)->load($now->copy()->subDays(7), now())->metrics([$this->clara->id => 'clara'])['conversas'])->toBe(4));
    expect(TeamMetrics::reason('Cliente é Baixa Renda'))->toBe('Baixa renda (Tarifa Social)')->and(TeamMetrics::reason('conta abaixo do mínimo'))->toBe('Conta abaixo do mínimo')->and(TeamMetrics::reason(''))->toBe('Outro motivo');
});

it('ranking: conta visível, volume mínimo e supervisor sem a nota que ele mesmo dá', function () {
    $now = now();
    foreach (range(1, 5) as $i) {
        ($this->talk)(['inicio', 'concluido'], $now->copy()->subHours(2 + $i), 15);
    }
    ($this->review)('ok', 8);
    ($this->as)(function () use ($now) {
        $facts = app(TeamMetrics::class)->load($now->copy()->subDay(), now());
        $board = app(TeamRanking::class)->build((new TeamRoster)->teams(), $facts);
        $clara = $board['atendentes'][0];
        // Sem CSAT: pesos de 85. nota 80×30, graves 100×15, conversão 100×20, FCR 100×10, TME 100×10.
        expect($clara['nota'])->toBe(92.9)->and($clara['posicao'])->toBe(1)->and(round(array_sum(array_column($clara['partes'], 'peso_real'))))->toBe(100.0);
        expect(array_column($board['supervisores'][0]['partes'], 'key'))->not->toContain('nota_media')->not->toContain('graves_pct')
            ->and($board['supervisores'][0]['name'])->toBe('Marta')->and($board['gerentes'][0]['name'])->toBe('Paulo')->and($board['equipes'][0]['name'])->toBe('Equipe Marta');

        $few = app(TeamRanking::class)->build((new TeamRoster)->teams(), app(TeamMetrics::class)->load($now->copy()->subHours(4), now()));
        expect($few['atendentes'][0]['classificado'])->toBeFalse()->and($few['atendentes'][0]['posicao'])->toBeNull();
    });
});

it('agenda em Brasília: fechamento, Daily ou semanal, checkpoints, uma equipe a cada 15 minutos', function () {
    ($this->as)(function () {
        $teams = (new TeamRoster)->teams();
        $two = [$teams[0], $teams[0]];
        $tz = 'America/Sao_Paulo';
        $slots = MeetingCalendar::between($two, Carbon::parse('2026-12-20 22:00', $tz), Carbon::parse('2026-12-22 07:00', $tz));
        $list = array_map(fn ($s) => $s['at']->copy()->setTimezone($tz)->format('D H:i').' '.$s['kind'], $slots);
        expect($list)->toBe(['Mon 00:00 fechamento', 'Mon 00:15 fechamento', 'Mon 06:00 semanal', 'Mon 06:15 semanal', 'Mon 12:00 checkpoint', 'Mon 12:15 checkpoint', 'Mon 18:00 checkpoint', 'Mon 18:15 checkpoint',
            'Tue 00:00 fechamento', 'Tue 00:15 fechamento', 'Tue 06:00 diaria', 'Tue 06:15 diaria']);
        expect($slots[0]['start']->copy()->setTimezone($tz)->format('d H:i'))->toBe('20 00:00')->and($slots[0]['end']->copy()->setTimezone($tz)->format('d H:i'))->toBe('21 00:00')
            ->and(MeetingCalendar::goalEnd('diaria', Carbon::parse('2026-12-22 06:15', $tz))->copy()->setTimezone($tz)->format('d H:i'))->toBe('23 00:00')
            ->and(MeetingCalendar::goalEnd('semanal', Carbon::parse('2026-12-21 06:00', $tz))->copy()->setTimezone($tz)->format('d H:i'))->toBe('28 00:00');
        expect($teams[0]->lead('fechamento')->key)->toBe('paulo')->and($teams[0]->lead('diaria')->key)->toBe('marta');
    });
});

it('a agenda começa a reunião devida uma vez, aceita até 2 h de atraso e registra a perdida', function () {
    $tz = 'America/Sao_Paulo';
    ($this->as)(fn () => Agent::query()->update(['created_at' => '2026-12-01']));
    Carbon::setTestNow(Carbon::parse('2026-12-22 05:00', $tz)->utc());
    expect(($this->as)(fn () => app(MeetingScheduler::class)->tick()))->toBeNull(); // só marca desde quando vale

    Carbon::setTestNow(Carbon::parse('2026-12-22 07:30', $tz)->utc()); // 1h30 atrasada
    $meeting = ($this->as)(fn () => app(MeetingScheduler::class)->tick());
    expect($meeting->kind)->toBe('diaria')->and($meeting->status)->toBe('em_andamento')->and($meeting->lead_agent_id)->toBe($this->marta->id);
    Queue::assertPushed(TeamMeetingJob::class, 1);
    expect(($this->as)(fn () => app(MeetingScheduler::class)->tick()))->toBeNull();

    // Sem atendimentos: registra sem chamar a IA.
    ($this->as)(fn () => app(MeetingRoom::class)->hold($meeting));
    expect($meeting->status)->toBe('sem_atividade')->and($this->flow->driver->requests)->toBe([]);

    Carbon::setTestNow(Carbon::parse('2026-12-22 21:00', $tz)->utc()); // desligado às 12h e às 18h
    expect(($this->as)(fn () => app(MeetingScheduler::class)->tick()))->toBeNull();
    ($this->as)(fn () => expect(TeamMeeting::query()->where('status', 'perdida')->count())->toBe(2)->and(TeamMeeting::query()->count())->toBe(3));

    // Desligada nas configurações, a agenda não faz nada.
    ($this->as)(fn () => TeamSettings::save($this->tenant, [TeamSettings::MEETINGS => false]));
    Carbon::setTestNow(Carbon::parse('2026-12-23 06:05', $tz)->utc());
    expect(($this->as)(fn () => app(MeetingScheduler::class)->tick()))->toBeNull();
    Carbon::setTestNow();
});

it('Daily: o supervisor fala, elogia, cobra, combina e define metas; o combinado vale até a próxima', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-22 06:05', 'America/Sao_Paulo')->utc()); // a meta do dia vence à meia-noite
    $now = now();
    ($this->talk)(['inicio', 'concluido'], $now->copy()->subHours(3));
    ($this->review)('grave', 6);
    $this->flow->driver->push(meetingOutput());
    $hold = fn (string $kind) => ($this->as)(function () use ($kind) {
        $room = app(MeetingRoom::class);
        $meeting = $room->open((new TeamRoster)->teams()[0], $kind, now(), now()->subDay(), now());

        return $room->hold($meeting);
    });
    $meeting = $hold('diaria');

    ($this->as)(function () use ($meeting) {
        expect($meeting->status)->toBe('concluida')->and($meeting->finished_at->isFuture())->toBeTrue()->and($meeting->isHappening())->toBeTrue()->and($meeting->cost_micros)->toBeGreaterThan(0);
        $entries = $meeting->entries()->get();
        expect($entries->pluck('kind')->all())->toBe(['numeros', 'fala', 'fala', 'elogio', 'bronca', 'combinado', 'meta', 'fala'])
            ->and($entries->last()->text)->toBe('Bom trabalho.')->and($entries[1]->agent_id)->toBe($this->marta->id)->and($entries[0]->text)->toContain('1 conversa, 1 venda (100%)');
        // Só o combinado entra nas orientações; elogio e bronca ficam no histórico.
        expect(AgentFeedback::query()->where('active', true)->pluck('text')->all())->toBe(['Conferir o prazo na base antes de responder.'])->and(AgentFeedback::query()->count())->toBe(3);
        // Meta só com dado atual e dentro dos limites.
        $goal = TeamGoal::query()->sole();
        expect($goal->metric)->toBe('nota_media')->and($goal->target)->toBe(8.5)->and($goal->baseline)->toBe(6.0)->and($goal->label())->toBe('Nota de qualidade ≥ 8,5');
        $request = $this->flow->driver->requests[0]['request'];
        expect($request->system)->toContain('Daily (Scrum)')->and($request->messages[0]->text)->toContain('Prazo errado.')->toContain('Clara (`clara`)');
    });

    // Seguinte: novo combinado toma o lugar do anterior; checkpoint não define metas.
    Carbon::setTestNow(now()->addHours(6));
    ($this->talk)(['inicio'], now()->subHour());
    $this->flow->driver->push(meetingOutput(['combinados' => [['para' => 'clara', 'texto' => 'Novo combinado.']]]));
    $second = $hold('checkpoint');
    ($this->as)(function () use ($second) {
        expect(AgentFeedback::query()->where('active', true)->pluck('text')->all())->toBe(['Novo combinado.'])->and(TeamGoal::query()->count())->toBe(1)
            ->and($second->entries()->where('kind', 'meta')->count())->toBe(0)
            ->and(collect($this->flow->driver->requests)->last()['request']->messages[0]->text)->toContain('Conferir o prazo na base')->toContain('Metas em andamento')->toContain('Ata da última reunião (Daily');
    });
    Carbon::setTestNow();
});

it('fechamento: o supervisor presta contas, o gerente conduz e propõe; metas são conferidas pelo sistema', function () {
    Carbon::setTestNow(now()->startOfHour());
    ($this->as)(function () {
        $room = app(MeetingRoom::class);
        $daily = $room->open((new TeamRoster)->teams()[0], 'diaria', now(), now()->subDay(), now());
        foreach ([['nota_media', 8.0], ['csat_pct', 80.0]] as [$metric, $target]) {
            TeamGoal::create(['meeting_id' => $daily->id, 'agent_id' => $this->clara->id, 'set_by_agent_id' => $this->marta->id, 'metric' => $metric, 'target' => $target, 'starts_at' => now(), 'ends_at' => now()->addHours(18)]);
        }
        $daily->update(['status' => 'sem_atividade']);
    });
    Carbon::setTestNow(now()->addHours(18));
    foreach (range(1, 5) as $i) {
        ($this->talk)(['inicio', 'concluido'], now()->subHours($i));
        ($this->review)('ok', 9);
    }
    $proposal = [...array_fill_keys(['agente', 'novo_prompt', 'modelo', 'contingencia', 'documento_titulo', 'documento_categoria', 'documento_conteudo', 'parametro', 'valor', 'descricao', 'fluxo_id'], null),
        'titulo' => 'Prazo na base', 'motivo' => 'faltou'];
    $this->flow->driver->push(
        meetingJson(['falas' => [['assunto' => 'resultado', 'texto' => 'Fechamos cinco vendas.']]]),
    )->push(
        meetingOutput(['combinados' => [['para' => 'marta', 'texto' => 'Elogiar acertos.']], 'propostas' => [
            [...$proposal, 'tipo' => 'conhecimento', 'documento_titulo' => 'Prazo', 'documento_categoria' => 'prazo', 'documento_conteudo' => 'Até 30 dias.'],
            [...$proposal, 'tipo' => 'prompt', 'agente' => 'clara', 'novo_prompt' => 'Outro prompt'], // reescrever prompt não é assunto de reunião
        ]]),
    );
    $meeting = ($this->as)(fn () => app(MeetingRoom::class)->hold(app(MeetingRoom::class)->open((new TeamRoster)->teams()[0], 'fechamento', now(), now()->subDay(), now())));

    ($this->as)(function () use ($meeting) {
        expect($meeting->error)->toBeNull()->and($meeting->status)->toBe('concluida')->and($meeting->lead_agent_id)->toBe($this->paulo->id);
        $entries = $meeting->entries()->get();
        expect($entries->where('kind', 'cobranca')->pluck('text')->all())->toContain('Clara: meta Nota de qualidade ≥ 8. Fez 9: atingida.')->toContain('Clara: meta Satisfação (CSAT) ≥ 80%. Poucos dados no período para cobrar.');
        expect($entries->where('kind', 'fala')->first()->agent_id)->toBe($this->marta->id)->and($entries->where('kind', 'fala')->last()->agent_id)->toBe($this->paulo->id);
        expect(ManagementProposal::query()->sole()->meeting_id)->toBe($meeting->id)->and(AgentFeedback::query()->where('active', true)->sole()->agent_id)->toBe($this->marta->id);
        expect($this->flow->driver->requests[1]['request']->messages[0]->text)->toContain('Fechamos cinco vendas.');
    });
    Carbon::setTestNow();
});

it('o supervisor sugere outro modelo para o atendente e a troca só acontece com aprovação', function () {
    $better = ($this->as)(fn () => ProviderModel::create([...$this->flow->model->only(['connection_id', 'capabilities']), 'model' => 'fake-melhor', 'label' => 'Melhor', 'enabled' => true]));
    $weak = ($this->as)(fn () => ProviderModel::create(['connection_id' => $this->flow->model->connection_id, 'capabilities' => ['tools' => false], 'model' => 'fake-sem-ferramentas', 'label' => 'Aaa', 'enabled' => true]));
    $original = $this->flow->model->id;
    ($this->as)(function () {
        $clara = $this->clara->fresh();
        $clara->forceFill(['tools' => ['base_conhecimento']])->save();
        app(AgentService::class)->publish($clara, 'teste');
    });
    $hold = function (?string $model, string $kind = 'diaria', ?string $request = null) {
        Carbon::setTestNow(now()->addHour());
        ($this->talk)(['inicio'], now()->subMinutes(30));

        return ($this->as)(function () use ($model, $kind, $request) {
            $labels = ProviderModel::query()->where('enabled', true)->orderBy('label')->pluck('id')->all();
            $item = [...array_fill_keys(['novo_prompt', 'contingencia', 'documento_titulo', 'documento_categoria', 'documento_conteudo', 'parametro', 'valor', 'descricao', 'fluxo_id'], null),
                'tipo' => 'modelo', 'agente' => 'clara', 'titulo' => 'Trocar o modelo', 'motivo' => 'Repete o erro.', 'modelo' => 'm'.(array_search($model, $labels, true) + 1)];
            $this->flow->driver->push(meetingOutput(['propostas' => $model === null ? [] : [$item]]));
            $room = app(MeetingRoom::class);

            return $room->hold($room->open((new TeamRoster)->teams()[0], $kind, now(), now()->subDay(), now(), request: $request));
        });
    };
    $allow = fn (array $settings) => ($this->as)(function () use ($settings) {
        $this->marta->forceFill(['settings' => [...$this->marta->settings, ...$settings]])->save();
        app(AgentService::class)->publish($this->marta, 'teste');
    });
    $count = fn () => ($this->as)(fn () => ManagementProposal::query()->count());
    $service = fn () => app(ProposalService::class);

    // Sem a permissão, o tipo nem é oferecido ao modelo e o que vier é descartado.
    $hold($better->id);
    expect($count())->toBe(0)->and($this->flow->driver->requests[0]['request']->system)->not->toContain('`propostas`');

    $allow(['sugerir_modelo' => true]);
    $hold($weak->id); // não aceita as ferramentas que a Clara usa
    expect($count())->toBe(0);
    $meeting = $hold($better->id);
    $sent = collect($this->flow->driver->requests)->last()['request'];
    expect($sent->system)->toContain('último recurso')->and($sent->messages[0]->text)->toContain('(`clara`) usa hoje `m');
    $hold($better->id, 'checkpoint'); // já pendente: não repete
    ($this->as)(function () use ($meeting, $better, $original, $service) {
        $proposal = ManagementProposal::query()->where('payload->provider_model_id', $better->id)->sole();
        expect($proposal->manager_id)->toBe($this->marta->id)->and($proposal->meeting_id)->toBe($meeting->id)->and($proposal->status)->toBe('pendente')
            ->and($meeting->entries()->where('kind', 'proposta')->count())->toBe(1)
            ->and($this->clara->fresh()->publishedVersion->provider_model_id)->toBe($original);
        $service()->reject($proposal, 'painel:ana', 'Caro demais.');
    });

    // Recusado: não insiste sozinho, mas volta se uma pessoa puser na pauta.
    $before = $count();
    $hold($better->id);
    expect($count())->toBe($before);
    $hold($better->id, 'avulsa', 'Avalie o modelo da Clara.');
    expect($count())->toBe($before + 1);

    // Um ajuste de prompt publicado no meio do caminho não invalida a troca e é mantido.
    ($this->as)(function () use ($better, $service) {
        $clara = $this->clara->fresh();
        $clara->forceFill(['prompt' => 'Prompt ajustado.'])->save();
        app(AgentService::class)->publish($clara, 'supervisao:marta');
        $done = $service()->approve(ManagementProposal::query()->where('status', 'pendente')->sole(), 'painel:ana');
        $version = $this->clara->fresh()->publishedVersion;
        expect($done->status)->toBe('aplicada')->and($version->provider_model_id)->toBe($better->id)->and($version->prompt)->toBe('Prompt ajustado.');
    });
    Carbon::setTestNow();
});

it('falha do modelo: a reunião fica como falhou, com o motivo, sem nada pela metade', function () {
    ($this->talk)(['inicio'], now()->subHour());
    $this->flow->driver->push(meetingJson(['falas' => []]))->push(meetingJson(['falas' => []]));
    $meeting = ($this->as)(fn () => app(MeetingRoom::class)->hold(app(MeetingRoom::class)->open((new TeamRoster)->teams()[0], 'checkpoint', now(), now()->subDay(), now())));
    expect($meeting->status)->toBe('falhou')->and($meeting->error)->toContain('formato');
    ($this->as)(fn () => expect(AgentFeedback::query()->count())->toBe(0));
});

it('CSAT: pergunta no fim, guarda a nota sem chamar o agente e só pergunta uma vez', function () {
    ($this->as)(fn () => TeamSettings::save($this->tenant, [TeamSettings::CSAT => true]));
    $n = 0;
    $send = function (string $text) use (&$n) {
        $id = $this->postMessage($this->key, $this->messagePayload(['text' => $text, 'message_id' => 'm'.++$n]))->json('turn_id');
        $this->travel(1)->minutes();
        $this->asTenant($this->tenant->fresh(), fn () => app(TurnOrchestrator::class)->run($id));

        return ($this->as)(fn () => Message::query()->where('turn_id', $id)->where('direction', 'out')->orderBy('part')->get()->pluck('content')->all());
    };

    $this->flow->driver->push(AgentFlow::out(['etapa' => 'fatura', 'mensagens' => ['Manda a fatura?']]));
    expect($send('oi'))->toBe(['Manda a fatura?']);
    $this->flow->driver->push(AgentFlow::out(['etapa' => 'concluido', 'mensagens' => ['Tudo certo!']]));
    expect($send('pronto'))->toBe(['Tudo certo!', Satisfaction::QUESTION]);
    $calls = count($this->flow->driver->requests);
    expect($send('Nota 5!'))->toBe([Satisfaction::thanks(5)])->and(count($this->flow->driver->requests))->toBe($calls);
    ($this->as)(fn () => expect(SatisfactionSurvey::query()->sole()->score)->toBe(5)->and(SatisfactionSurvey::query()->sole()->agent_id)->toBe($this->clara->id));

    $this->flow->driver->push(AgentFlow::out(['etapa' => 'concluido', 'mensagens' => ['Em até 5 dias.']]));
    expect($send('4'))->toBe(['Em até 5 dias.']); // já respondeu: um número agora é conversa
    ($this->as)(fn () => expect(app(TeamMetrics::class)->load(now()->subDay(), now())->metrics([$this->clara->id => 'clara'])['csat_pct'])->toBe(100.0));
});

it('CSAT: o que é nota e o que não é', function (string $text, ?int $score, bool $only = true) {
    expect(Satisfaction::parse($text))->toBe($score === null ? null : ['score' => $score, 'only' => $only]);
})->with([
    ['5', 5], ['nota 4', 4], ['5/5', 5], ['3 estrelas', 3], ['⭐⭐⭐⭐', 4], ['5 ⭐', 5], ['5!', 5], ['2, demorou muito', 2, false], ["4\nquando chega o boleto?", 4, false],
    ['50', null], ['10', null], ['2 boletos', null], ['0', null], ['oi', null], ['6', null], ['5 dias?', null],
]);

it('escritório: quem atende fica na PA mesmo com a equipe em reunião', function () {
    ($this->as)(function () {
        $room = app(MeetingRoom::class);
        $room->open((new TeamRoster)->teams()[0], 'checkpoint', now(), now()->subHours(6), now());
        $of = fn () => collect(app(OfficeState::class)->snapshot()['people'])->keyBy('name');
        expect($of()['Clara'])->toMatchArray(['place' => 'sala', 'status' => 'reuniao'])->and($of()['Marta']['place'])->toBe('sala')->and($of()['Paulo']['place'])->toBe('pa');

        AgentPresence::start($this->tenant->id, 'agente:clara', null);
        expect($of()['Clara'])->toMatchArray(['place' => 'pa', 'status' => 'atendendo', 'leftMeeting' => true])->and($of()['Marta']['place'])->toBe('sala');
    });
});

it('painel: telas, convocar reunião, opções e perfis', function () {
    $base = '/painel/'.$this->tenant->slug;
    $admin = Panel::user();
    ($this->talk)(['inicio'], now()->subHour());
    $this->actingAs($admin)->get("$base/escritorio")->assertOk()->assertInertia(fn (Assert $p) => $p->component('Office/Index')->has('office.people', 3)->has('office.next', 4));
    $this->get("$base/escritorio/estado")->assertOk()->assertJsonPath('teams.0.name', 'Equipe Marta');
    $this->get("$base/desempenho?periodo=hoje")->assertOk()->assertInertia(fn (Assert $p) => $p->component('Performance/Index')->has('ranking.atendentes', 1));

    $this->post("$base/reunioes", ['team' => $this->marta->id, 'period' => '24h', 'request' => 'Falar do prazo'])->assertRedirect();
    $meeting = ($this->as)(fn () => TeamMeeting::query()->sole());
    Queue::assertPushed(TeamMeetingJob::class);
    $this->post("$base/reunioes", ['team' => $this->marta->id, 'period' => '24h'])->assertSessionHas('error');
    $this->flow->driver->push(meetingOutput());
    app()->call([new TeamMeetingJob($this->tenant->id, $meeting->id), 'handle']);

    // Ao vivo, as falas aparecem no ritmo da conversa e a ata só no fim.
    $this->get("$base/reunioes/{$meeting->id}/estado")->assertOk()->assertJsonPath('happening', true)->assertJsonPath('minutes', null)->assertJsonCount(1, 'entries');
    $this->travel(5)->minutes();
    $this->get("$base/reunioes/{$meeting->id}/estado")->assertJsonPath('happening', false)->assertJsonPath('status', 'concluida')->assertJsonCount(7, 'entries');
    $this->get("$base/reunioes/{$meeting->id}")->assertOk()->assertInertia(fn (Assert $p) => $p->component('Meetings/Index')->where('selected.request', 'Falar do prazo')->has('meetings', 1));
    $this->get("$base/reunioes/nao-existe")->assertNotFound();

    $this->put("$base/configuracoes", ['team' => ['csat' => true]])->assertSessionHasNoErrors();
    expect(TeamSettings::csat($this->tenant->fresh()))->toBeTrue();

    $viewer = Panel::user(Role::Leitura, [], $this->tenant);
    $this->actingAs($viewer)->get("$base/reunioes")->assertOk();
    $this->post("$base/reunioes", ['team' => $this->marta->id, 'period' => '24h'])->assertForbidden();
});

it('bem-estar: níveis com o cálculo aberto, sem dados vira nulo e quem lidera tem só dois', function () {
    ($this->talk)(array_fill(0, 12, 'fatura'), now()->subHours(3));
    ($this->as)(function () {
        $call = fn (string $purpose, int $tokens, int $latency, Carbon $at, string $status = 'ok') => LlmCall::create(['conversation_id' => $this->lastExecution->conversation_id, 'slot' => 'agente', 'purpose' => $purpose, 'model' => 'fake',
            'input_tokens' => $tokens, 'latency_ms' => $latency, 'attempt' => 1, 'status' => $status])->forceFill(['created_at' => $at])->save();
        $now = fn () => app(Wellbeing::class)->now(Agent::query()->whereIn('key', ['clara', 'marta'])->with('publishedVersion')->get()->keyBy('id'));

        expect($now()[$this->clara->id]['estado'])->toBeNull()->and($now()[$this->clara->id]['niveis']['sobrecarga'])->toBe(['valor' => null, 'partes' => []]);

        foreach (range(1, 30) as $i) {
            $call('agente:clara', 8000, 2000, now()->subDays(3)->addMinutes($i));
        }
        foreach (range(1, 10) as $i) {
            $call('agente:clara', 16000, 6000, now()->subHours(2)->addMinutes($i), $i === 1 ? 'error' : 'ok');
        }
        foreach (range(1, 10) as $i) {
            SupervisionReview::create(['supervisor_id' => $this->marta->id, 'supervisor_version_id' => $this->marta->published_version_id, 'conversation_id' => $this->lastExecution->conversation_id,
                'test_agent_id' => $this->clara->id, 'status' => 'ok', 'verdict' => $i <= 2 ? 'grave' : 'ok', 'score' => $i <= 2 ? 3 : 9, 'summary' => 'x', 'correction_status' => $i <= 2 ? 'substituida' : 'nenhuma',
                // Uma pessoa corrigiu a 3ª para ok: o tipo de erro deixa de contar.
                'error_types' => $i <= 3 ? [['agente' => $this->clara->id, 'tipo' => 'inventou']] : []]);
        }
        AgentFeedback::create(['agent_id' => $this->clara->id, 'from_agent_id' => $this->marta->id, 'kind' => 'elogio', 'text' => 'bom']);
        AgentFeedback::create(['agent_id' => $this->clara->id, 'from_agent_id' => $this->marta->id, 'kind' => 'bronca', 'text' => 'ruim']);

        $mood = $now();
        $clara = $mood[$this->clara->id];
        $parts = array_column($clara['niveis']['sobrecarga']['partes'], 'pontos', 'label');
        expect($parts['Tamanho do que precisa ler'])->toBe(100)->and($parts['Demora para responder'])->toBe(100)->and($parts['Falhas nas chamadas'])->toBe(50)
            ->and($parts['Respostas em conversas longas'])->toBe(100)->and($parts['Clientes ao mesmo tempo'])->toBe(0)
            ->and($clara['niveis']['sobrecarga']['valor'])->toBe(78)
            // 2 de 10 respostas, numa escala em que 30% é o máximo.
            ->and($clara['niveis']['delirio']['valor'])->toBe(67)->and($clara['estado'])->toBe('delirando')
            // (78 × 40 + 50 × 20 + 80 × 20) ÷ 80: sem metas, o peso delas sai da conta.
            ->and($clara['niveis']['satisfacao']['valor'])->toBe(72)
            ->and($clara['niveis']['felicidade']['valor'])->toBe(50);
        expect(array_keys($mood[$this->marta->id]['niveis']))->toBe(['satisfacao', 'sobrecarga'])->and($mood[$this->marta->id]['niveis']['satisfacao']['valor'])->toBeNull();

        $days = app(Wellbeing::class)->history(Agent::query()->where('key', 'clara')->with('publishedVersion')->get()->keyBy('id'), 14)[$this->clara->id];
        expect($days)->toHaveCount(14)->and($days[0]['felicidade'])->toBeNull()->and(array_filter(array_column($days, 'sobrecarga'), fn ($v) => $v !== null))->not->toBeEmpty();
    });
});

it('delírio: três respostas abrem um aviso só, dispensar fecha e leitor não fecha', function () {
    Queue::fake();
    ($this->talk)(['inicio'], now()->subHour());
    $make = fn (array $types) => ($this->as)(function () use ($types) {
        $review = SupervisionReview::create(['supervisor_id' => $this->marta->id, 'supervisor_version_id' => $this->marta->published_version_id, 'conversation_id' => $this->lastExecution->conversation_id,
            'test_agent_id' => $this->clara->id, 'status' => 'ok', 'verdict' => $types === [] ? 'ok' : 'grave', 'score' => 3, 'summary' => 'x',
            'error_types' => array_map(fn (string $t) => ['agente' => $this->clara->id, 'tipo' => $t], $types)]);
        DeliriumWatch::check($review, $this->clara->id);
    });
    $open = fn () => ($this->as)(fn () => AgentAlert::query()->whereNull('closed_at')->get());
    $make(['inventou']);
    $make(['forma']);
    $make(['insistiu']);
    expect($open())->toHaveCount(0);
    $make(['inventou']);
    $make(['ignorou_cliente']);
    expect($open())->toHaveCount(1)->and($open()[0]->text)->toContain('Clara está com sinais de delírio: 3 das últimas 4', 'afirmou sem base (2)');

    $base = "/painel/{$this->tenant->slug}";
    $this->actingAs(Panel::user(Role::Leitura, tenant: $this->tenant))->getJson("$base/alertas")->assertOk()->assertJsonCount(1);
    $this->postJson("$base/alertas/{$open()[0]->id}/visto")->assertForbidden();
    $this->actingAs(Panel::user(Role::Operador, tenant: $this->tenant))->postJson("$base/alertas/{$open()[0]->id}/visto")->assertOk()->assertJsonCount(0);

    // O que a pessoa já viu não abre de novo; três casos novos, sim. E some sozinho quando normaliza.
    Carbon::setTestNow(now()->addSecond());
    $make(['inventou']);
    $make(['inventou']);
    expect($open())->toHaveCount(0);
    $make(['inventou']);
    expect($open())->toHaveCount(1);
    ($this->as)(fn () => AgentAlert::query()->whereNull('closed_at')->update(['analysis_status' => 'pronta']));
    foreach (range(1, 9) as $i) {
        Carbon::setTestNow(now()->addSecond());
        $make([]);
    }
    expect($open())->toHaveCount(0)->and(($this->as)(fn () => AgentAlert::query()->where('closed_by', 'sistema')->count()))->toBe(1);
});

it('reunião: recebe os níveis, arquiva orientações antigas e só as da própria equipe', function () {
    ($this->talk)(['inicio', 'fatura'], now()->subHours(2));
    ($this->review)('grave', 3);
    ($this->as)(function () {
        foreach (range(1, 12) as $i) {
            AgentFeedback::create(['agent_id' => $this->clara->id, 'from_agent_id' => $this->marta->id, 'kind' => 'bronca', 'text' => "Orientação $i"])->forceFill(['created_at' => now()->subMinutes(60 - $i)])->save();
        }
        $this->flow->driver->push(meetingOutput(['retornos' => [], 'combinados' => [], 'metas' => [], 'arquivar' => [['orientacao' => 'o9', 'motivo' => 'Já resolvidas.'], ['orientacao' => 'o1', 'motivo' => ''], ['orientacao' => 'x7', 'motivo' => 'não existe']]]));
        $meeting = app(MeetingRoom::class)->open((new TeamRoster)->find($this->marta->id), TeamMeeting::DAILY, now(), now()->subDay(), now());
        $meeting = app(MeetingRoom::class)->hold($meeting);

        $request = collect($this->flow->driver->requests)->last()['request'];
        expect($meeting->status)->toBe('concluida', (string) $meeting->error)
            ->and($request->messages[0]->text)->toContain('# Bem-estar nas últimas 24 horas', 'Clara, delirio: sem dados suficientes', '- `o1` Clara (bronca, de Marta): Orientação 12', '- `o9` Clara: 4 orientações mais antigas')
            ->and(AgentFeedback::query()->where('active', true)->count())->toBe(7)
            ->and(AgentFeedback::query()->where('archived_by', 'reuniao:diaria')->count())->toBe(5)
            ->and($meeting->entries()->where('kind', 'sistema')->pluck('text')->all())->toBe(['Clara: 4 orientações antigas arquivadas. Motivo: Já resolvidas.', 'Clara: orientação arquivada: "Orientação 12"']);
    });
});

it('aviso de delírio: mostra os casos, analisa a causa e a correção espera aprovação (D-152)', function () {
    Queue::fake();
    $prompt = "Regras: o termo chega em até 48 horas.\n[FIXO]\nRoteiro: você recebe o termo no final do atendimento.\n[/FIXO]\nSeja cordial com todos.";
    $publish = fn (string $text) => ($this->as)(function () use ($text) {
        $agent = Agent::query()->findOrFail($this->clara->id);
        $agent->forceFill(['prompt' => $text, 'prompt_mode' => Agent::MODE_MANUAL])->save();

        return app(AgentService::class)->publish($agent, 'teste')->version;
    });
    $publish($prompt);
    $delirium = fn (int $n) => ($this->as)(function () use ($n) {
        foreach (range(1, $n) as $i) {
            $review = SupervisionReview::create(['supervisor_id' => $this->marta->id, 'supervisor_version_id' => $this->marta->published_version_id, 'conversation_id' => $this->lastExecution->conversation_id,
                'turn_id' => $this->lastExecution->turn_id, 'test_agent_id' => $this->clara->id, 'status' => 'ok', 'verdict' => 'grave', 'score' => 3, 'summary' => "Prazo inventado $i",
                'original_reply' => ['O termo chega no final do atendimento. Fale em ana@exemplo.com'], 'correction' => ['O termo chega em até 48 horas.'], 'correction_status' => 'substituida',
                'error_types' => [['agente' => $this->clara->id, 'tipo' => 'inventou']]]);
            DeliriumWatch::check($review, $this->clara->id);
        }
    });
    $open = fn () => ($this->as)(fn () => AgentAlert::query()->whereNull('closed_at')->sole());
    $fix = fn (array $over = []) => [...['tipo' => 'prompt', 'titulo' => 'Alinhar o prazo do termo', 'motivo' => 'O roteiro contradiz a regra.', 'trechos' => [], 'orientacoes' => [], 'modelo' => null,
        'documento_titulo' => null, 'documento_categoria' => null, 'documento_conteudo' => null, 'descricao' => null], ...$over];
    $answer = fn (array $fixes) => meetingJson(['diagnostico' => 'O roteiro manda dizer um prazo que a regra proíbe.', 'causa' => 'prompt',
        'casos' => [['caso' => 'c1', 'disse' => 'Chega no final do atendimento.', 'correto' => 'Até 48 horas.'], ['caso' => 'c99', 'disse' => 'x', 'correto' => 'x']], 'correcoes' => $fixes]);
    $good = ['trechos' => [['trecho_atual' => 'Roteiro: você recebe o termo no final do atendimento.', 'trecho_novo' => 'Roteiro: você recebe o termo em até 48 horas.']]];
    $run = fn () => (new DeliriumAnalysisJob($this->tenant->id, $open()->id))->handle(app(TenantContext::class));

    ($this->talk)(['inicio'], now()->subHour());
    $delirium(4);
    Queue::assertPushed(DeliriumAnalysisJob::class, 1);
    expect($open()->review_ids)->toHaveCount(4)->and($open()->analysis_status)->toBe('analisando');

    // O primeiro trecho não existe no prompt: pede de novo. Sem a permissão (D-150), a troca de modelo é descartada.
    $this->flow->driver->push($answer([$fix(['trechos' => [['trecho_atual' => 'Este trecho não existe no prompt.', 'trecho_novo' => 'x']]])]));
    $this->flow->driver->push($answer([$fix($good), $fix(['tipo' => 'modelo', 'modelo' => 'm1', 'titulo' => 'Trocar o modelo'])]));
    $run();
    $requests = $this->flow->driver->requests;
    expect($requests)->toHaveCount(2)->and($requests[0]['request']->messages[0]->text)->toContain('## `c1`: afirmou sem base', 'Roteiro: você recebe o termo no final', 'Cliente: oi')
        ->and(collect($requests[1]['request']->messages)->last()->text)->toContain('não existe no prompt atual');
    $alert = $open();
    $proposal = ($this->as)(fn () => ManagementProposal::query()->where('alert_id', $alert->id)->sole());
    expect($alert->analysis_status)->toBe('pronta')->and($alert->analysis['casos'])->toHaveCount(1)->and($alert->analysis['descartadas'][0]['titulo'])->toBe('Trocar o modelo')
        ->and($proposal->status)->toBe('pendente')->and($proposal->manager_id)->toBe($this->marta->id)->and($proposal->payload['mexe_em_fixo'])->toBeTrue()
        ->and(($this->as)(fn () => $this->clara->fresh()->publishedVersion->prompt))->toBe($prompt);

    // A tela mostra os casos com os dados pessoais mascarados; só admin decide e só operador pede análise.
    $base = "/painel/{$this->tenant->slug}";
    $this->actingAs(Panel::user(Role::Leitura, tenant: $this->tenant))->get("$base/alertas/{$alert->id}")->assertOk()->assertInertia(fn (Assert $page) => $page->component('Alerts/Show')
        ->has('cases', 4)->where('cases.0.said', 'Chega no final do atendimento.')->where('cases.0.reply.0', fn (string $t) => ! str_contains($t, 'ana@'))->where('cases.0.client.0', 'oi')
        ->where('alert.cause', 'O prompt do agente')->has('proposals', 1)->where('canDecide', false)->where('agentAlerts.0.pending', 1));
    $this->post("$base/alertas/{$alert->id}/analisar")->assertForbidden();
    $this->post("$base/gestao/propostas/{$proposal->id}/aprovar")->assertForbidden();

    // Com correção pendente, o aviso não some sozinho.
    ($this->as)(function () {
        foreach (range(1, 10) as $i) {
            DeliriumWatch::check(SupervisionReview::create(['supervisor_id' => $this->marta->id, 'supervisor_version_id' => $this->marta->published_version_id, 'conversation_id' => $this->lastExecution->conversation_id,
                'test_agent_id' => $this->clara->id, 'status' => 'ok', 'verdict' => 'ok', 'score' => 10, 'summary' => 'x', 'error_types' => []]), $this->clara->id);
        }
    });
    expect($open()->id)->toBe($alert->id);

    // Pedir outra análise troca a correção pendente.
    $this->actingAs(Panel::user(Role::Admin, tenant: $this->tenant))->post("$base/alertas/{$alert->id}/analisar")->assertSessionHas('status');
    $this->post("$base/alertas/{$alert->id}/analisar")->assertSessionHas('error');
    $old = ($this->as)(fn () => AgentFeedback::create(['agent_id' => $this->clara->id, 'from_agent_id' => $this->marta->id, 'kind' => 'bronca', 'text' => 'Nunca diga o prazo.']));
    $this->flow->driver->push($answer([$fix($good), $fix(['tipo' => 'orientacao', 'titulo' => 'Retirar bronca injusta', 'orientacoes' => ['o1', 'o9']])]));
    $run();
    expect(collect($this->flow->driver->requests)->last()['request']->messages[0]->text)->toContain('- `o1`: Nunca diga o prazo.');
    $guidance = ($this->as)(fn () => ManagementProposal::query()->where('alert_id', $alert->id)->where('kind', 'orientacao')->sole());
    expect(($this->as)(fn () => $old->fresh()->active))->toBeTrue();
    $this->post("$base/gestao/propostas/{$guidance->id}/aprovar")->assertSessionHas('status');
    expect(($this->as)(fn () => $old->fresh()->active))->toBeFalse()->and($open()->id)->toBe($alert->id); // ainda falta decidir a outra
    expect(($this->as)(fn () => $proposal->fresh()->status))->toBe('obsoleta');
    $second = ($this->as)(fn () => ManagementProposal::query()->where('alert_id', $alert->id)->where('status', 'pendente')->sole());

    // Outra parte do prompt mudou no meio do caminho: a troca do trecho continua valendo e preserva a mudança.
    $publish(str_replace('cordial', 'gentil', $prompt));
    $this->post("$base/gestao/propostas/{$second->id}/aprovar")->assertSessionHas('status');
    ($this->as)(function () use ($second, $alert) {
        expect($second->fresh()->status)->toBe('aplicada')->and($this->clara->fresh()->publishedVersion->prompt)->toContain('termo em até 48 horas.', 'Seja gentil')->not->toContain('final do atendimento')
            ->and($alert->fresh()->closed_at)->not->toBeNull()->and($alert->fresh()->closed_by)->toContain('painel:');
    });
});

it('aviso de delírio: o trecho mudou antes da aprovação e a análise que falha pode ser repetida (D-152)', function () {
    Queue::fake();
    ($this->talk)(['inicio'], now()->subHour());
    ($this->as)(function () {
        $review = SupervisionReview::create(['supervisor_id' => $this->marta->id, 'supervisor_version_id' => $this->marta->published_version_id, 'conversation_id' => $this->lastExecution->conversation_id,
            'test_agent_id' => $this->clara->id, 'status' => 'ok', 'verdict' => 'grave', 'score' => 3, 'summary' => 'x', 'error_types' => [['agente' => $this->clara->id, 'tipo' => 'inventou']]]);
        $alert = AgentAlert::create(['agent_id' => $this->clara->id, 'kind' => 'delirio', 'text' => 'x', 'review_id' => $review->id, 'review_ids' => [$review->id]]);
        $agent = Agent::query()->findOrFail($this->clara->id);
        $proposal = ManagementProposal::create(['manager_id' => $this->marta->id, 'alert_id' => $alert->id, 'kind' => 'prompt', 'target_agent_id' => $agent->id, 'title' => 't', 'rationale' => 'r',
            'payload' => ['prompt' => 'novo', 'trechos' => [['trecho_atual' => 'Um trecho que já não está lá.', 'trecho_novo' => 'x']]], 'before' => ['version_id' => Str::uuid7()->toString(), 'version' => 1, 'prompt' => 'velho']]);
        expect(app(ProposalService::class)->approve($proposal, 'painel:ana')->status)->toBe('obsoleta')->and($alert->fresh()->closed_at)->toBeNull();

        expect(DeliriumDoctor::request($alert))->toBeTrue()->and(DeliriumDoctor::request($alert))->toBeFalse();
        $this->flow->driver->push(meetingJson(['diagnostico' => '']));
        $this->flow->driver->push(meetingJson(['diagnostico' => '']));
        app(DeliriumDoctor::class)->diagnose($alert->fresh());
        expect($alert->fresh()->analysis_status)->toBe('falhou')->and($alert->fresh()->analysis['erro'])->toContain('não seguiu o formato')
            ->and(DeliriumDoctor::request($alert->fresh()))->toBeTrue();
    });
});
