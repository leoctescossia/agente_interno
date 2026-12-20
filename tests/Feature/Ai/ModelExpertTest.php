<?php

use App\Domain\Ai\Agents\AgentService;
use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Chat\ChatResult;
use App\Domain\Ai\Chat\ChatUsage;
use App\Domain\Ai\Management\ManagementTriggers;
use App\Domain\Ai\Management\Models\ManagementProposal;
use App\Domain\Ai\Management\Models\ManagementReport;
use App\Domain\Ai\Management\ProposalService;
use App\Domain\Ai\ModelExpert\ModelChecks;
use App\Domain\Ai\ModelExpert\ModelExpert;
use App\Domain\Ai\Providers\Models\ProviderModel;
use App\Domain\Ai\Providers\ProviderType;
use App\Domain\Llm\Models\LlmCall;
use App\Domain\Panel\Role;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\ModelExpertRunJob;
use App\Jobs\SuperviseTurnJob;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\AgentFlow;
use Tests\Support\Panel;

function expertOutput(array $over = []): ChatResult
{
    $data = [
        'relatorio' => "## Graves\nA Clara usa um modelo sem ferramentas.",
        'avaliacoes' => [['agente' => 'clara', 'situacao' => 'grave', 'comentario' => 'Perde a base de conhecimento.'],
            ['agente' => 'bruno', 'situacao' => 'atencao', 'comentario' => 'Modelo caro para triagem.']],
        'propostas' => [
            ['agente' => 'clara', 'modelo' => 'm1', 'contingencia' => null, 'titulo' => 'Clara no Fake 1', 'motivo' => 'aceita ferramentas e custa pouco'],
            ['agente' => 'bruno', 'modelo' => 'm3', 'contingencia' => null, 'titulo' => 'Bruno no Simples', 'motivo' => 'mais barato'],
        ],
        ...$over,
    ];

    return new ChatResult((string) json_encode($data, JSON_UNESCAPED_UNICODE), '', [], new ChatUsage(input: 2000, output: 400), ChatResult::STOP_END, 'fake-1');
}

beforeEach(function () {
    ['tenant' => $this->tenant] = $this->makeClient();
    $this->as = fn (Closure $fn) => $this->asTenant($this->tenant, $fn);
    $this->flow = ($this->as)(fn () => AgentFlow::make(agents: ['clara' => ['name' => 'Clara', 'tools' => ['base_conhecimento']], 'bruno' => ['name' => 'Bruno']]));
    ($this->as)(function () {
        $connection = $this->flow->model->connection;
        // m1 = Fake 1 (o modelo do fluxo), m2 = Limitado (sem ferramentas nem saída estruturada), m3 = Simples (sem ferramentas)
        $this->limited = ProviderModel::create(['connection_id' => $connection->id, 'model' => 'limitado', 'label' => 'Limitado', 'enabled' => true,
            'capabilities' => ['tools' => false, 'structured_output' => false], 'max_output_tokens' => 1000, 'input_per_mtok_micros' => 100_000, 'output_per_mtok_micros' => 400_000]);
        $this->simple = ProviderModel::create(['connection_id' => $connection->id, 'model' => 'simples', 'label' => 'Simples', 'enabled' => true,
            'capabilities' => ['tools' => false, 'structured_output' => true]]);
        $service = app(AgentService::class);
        $clara = $this->flow->agents['clara'];
        $clara->forceFill(['provider_model_id' => $this->limited->id, 'effort' => 'high'])->save();
        $service->publish($clara, 'teste');

        $this->expert = $service->create(['key' => 'iris', 'name' => 'Íris', 'kind' => Agent::KIND_SUPERVISION, 'role' => 'Especialista em modelos', 'prompt' => 'Você é a especialista.',
            'provider_model_id' => $this->flow->model->id, 'settings' => ['nivel' => Agent::LEVEL_MODEL_EXPERT, 'supervisiona' => [], 'relatorio' => 'diario', 'sugerir_modelo' => true]]);
        $service->publish($this->expert, 'teste');
        $this->expert = $this->expert->fresh();
    });
    $this->run = fn (string $trigger = ManagementReport::DAILY) => ($this->as)(fn () => app(ModelExpert::class)->run($this->expert->fresh(), $trigger));
});

it('o sistema confere compatibilidade e uso de cada agente', function () {
    ($this->as)(function () {
        $bruno = $this->flow->agents['bruno'];
        foreach (range(1, 6) as $i) {
            (new LlmCall)->forceFill(['slot' => 'agente', 'purpose' => 'agente:bruno', 'model' => 'fake-1', 'provider' => 'anthropic', 'provider_model_id' => $this->flow->model->id,
                'status' => $i <= 2 ? 'error' : 'ok', 'error' => $i <= 2 ? 'HTTP 529 sobrecarregado' : null, 'input_tokens' => 1000, 'output_tokens' => $i === 6 ? 4096 : 100, 'latency_ms' => 900])->save();
        }

        $agents = Agent::query()->active()->with('publishedVersion')->get();
        $found = collect(app(ModelChecks::class)->inspect($agents, ProviderModel::query()->with('connection')->get()->keyBy('id'), now()->subDay(), now()->addMinute()))
            ->keyBy(fn ($f) => $f['agent']->key);

        $codes = fn (string $key) => array_column($found[$key]['problemas'], 'codigo');
        expect($found['clara']['situacao'])->toBe('grave')
            ->and($codes('clara'))->toContain('sem_ferramentas', 'sem_saida_estruturada', 'esforco_ignorado', 'teto_de_saida', 'sem_contingencia');
        expect($found['bruno']['situacao'])->toBe('grave')
            ->and($codes('bruno'))->toContain('erros_do_provedor', 'resposta_no_teto')
            ->and($found['bruno']['uso']['chamadas'])->toBe(6)->and($found['bruno']['uso']['erros'])->toBe(2);
        expect($found['iris']['situacao'])->toBe('ok');

        // Modelo desabilitado e contingência na mesma conexão.
        $bruno->forceFill(['fallback_model_id' => $this->simple->id])->save();
        app(AgentService::class)->publish($bruno, 'teste');
        $this->flow->model->forceFill(['enabled' => false])->save();
        $again = collect(app(ModelChecks::class)->inspect(Agent::query()->active()->with('publishedVersion')->get(), ProviderModel::query()->with('connection')->get()->keyBy('id'), now()->subDay(), now()->addMinute()))
            ->keyBy(fn ($f) => $f['agent']->key);
        expect(array_column($again['bruno']['problemas'], 'codigo'))->toContain('modelo_desabilitado', 'contingencia_mesma_conexao');
    });
});

it('o especialista escreve o relatório e só guarda trocas compatíveis', function () {
    $this->flow->driver->push(expertOutput());
    $report = ($this->run)();

    ($this->as)(function () use ($report) {
        expect($report->status)->toBe('ok')->and($report->manager_id)->toBe($this->expert->id)->and($report->content)->toContain('sem ferramentas');
        $rows = collect($report->stats['verificacao'])->keyBy('agente');
        expect($rows)->toHaveCount(3)
            ->and($rows['clara']['situacao'])->toBe('grave')->and($rows['clara']['comentario'])->toBe('Perde a base de conhecimento.')
            ->and($rows['bruno']['situacao'])->toBe('atencao') // a avaliação do especialista pesa mais que a do sistema
            ->and($report->stats['resumo'])->toBe(['ok' => 1, 'atencao' => 1, 'grave' => 1]);

        // Bruno não usa ferramentas: o "Simples" serve para ele.
        $proposals = ManagementProposal::query()->orderBy('title')->get();
        expect($proposals->pluck('title')->all())->toBe(['Bruno no Simples', 'Clara no Fake 1'])
            ->and($proposals->every(fn ($p) => $p->kind === 'modelo' && $p->manager_id === $this->expert->id && $p->report_id === $report->id))->toBeTrue();

        $brief = $this->flow->driver->requests[0]['request']->messages[0]->text;
        expect($brief)->toContain('Clara (`clara`)')->toContain('`m2`: Limitado')->toContain('[grave]')
            ->and($this->flow->driver->requests[0]['request']->system)->toContain('Como entregar a verificação');
    });

    // Segunda verificação: troca pendente não se repete; modelo sem ferramentas para quem usa ferramentas é recusado.
    $this->flow->driver->push(expertOutput(['propostas' => [
        ['agente' => 'clara', 'modelo' => 'm1', 'contingencia' => null, 'titulo' => 'De novo', 'motivo' => 'x'],
        ['agente' => 'clara', 'modelo' => 'm3', 'contingencia' => null, 'titulo' => 'Clara no Simples', 'motivo' => 'mais barato'],
    ]]));
    $second = ($this->run)();
    ($this->as)(fn () => expect(collect($second->stats['propostas_descartadas'])->pluck('motivo')->implode(' | '))->toContain('pendente')->toContain('ferramentas')
        ->and(ManagementProposal::query()->count())->toBe(2));

    // Aprovar publica a troca no agente.
    ($this->as)(function () {
        $proposal = ManagementProposal::query()->where('title', 'Clara no Fake 1')->sole();
        app(ProposalService::class)->approve($proposal, 'painel:ana@x');
        expect($proposal->fresh()->status)->toBe('aplicada')->and($this->flow->agents['clara']->fresh()->publishedVersion->provider_model_id)->toBe($this->flow->model->id);
    });
});

it('rejeita troca para modelo com problema grave e respeita a recusa recente', function () {
    ($this->as)(function () {
        $this->simple->forceFill(['available' => false])->save();
        ManagementProposal::create(['manager_id' => $this->expert->id, 'kind' => 'modelo', 'target_agent_id' => $this->flow->agents['clara']->id, 'title' => 'antes', 'rationale' => 'r',
            'payload' => ['provider_model_id' => $this->flow->model->id], 'status' => 'recusada', 'decided_at' => now()->subDays(2), 'decision_note' => 'caro']);
    });
    $this->flow->driver->push(expertOutput());
    $report = ($this->run)();
    ($this->as)(function () use ($report) {
        $reasons = collect($report->stats['propostas_descartadas'])->pluck('motivo')->implode(' | ');
        expect($reasons)->toContain('recusado para este agente nos últimos 30 dias')->toContain('sumiu da listagem')
            ->and(ManagementProposal::query()->where('status', 'pendente')->count())->toBe(0);
        expect($this->flow->driver->requests[0]['request']->messages[0]->text)->toContain('motivo da recusa: caro');
    });

    // Pedido manual ignora a espera da recusa.
    $this->flow->driver->push(expertOutput());
    ($this->run)(ManagementReport::MANUAL);
    ($this->as)(fn () => expect(ManagementProposal::query()->where('status', 'pendente')->pluck('title')->all())->toBe(['Clara no Fake 1']));
});

it('sem permissão de propor, só relata; com o próprio modelo desabilitado, guarda a conferência do sistema', function () {
    ($this->as)(function () {
        $this->expert->forceFill(['settings' => [...$this->expert->settings, 'sugerir_modelo' => false]])->save();
        app(AgentService::class)->publish($this->expert->fresh(), 'teste');
    });
    $this->flow->driver->push(expertOutput());
    $report = ($this->run)();
    ($this->as)(fn () => expect($report->status)->toBe('ok')->and(ManagementProposal::query()->count())->toBe(0)
        ->and($this->flow->driver->requests[0]['request']->system)->toContain('não tem permissão para propor'));

    ($this->as)(fn () => $this->flow->model->forceFill(['enabled' => false])->save());
    $failed = ($this->run)();
    ($this->as)(fn () => expect($failed->status)->toBe('falhou')->and($failed->error)->toContain('não está habilitado')
        ->and(collect($failed->stats['verificacao'])->firstWhere('agente', 'bruno')['situacao'])->toBe('grave'));
});

it('verificação periódica e o especialista não revisa turnos', function () {
    Queue::fake();
    ($this->as)(function () {
        expect(app(ManagementTriggers::class)->duePeriodic())->toBe(1);
        Queue::assertPushed(ModelExpertRunJob::class, fn ($job) => $job->expertId === $this->expert->id && $job->trigger === 'diario');
        ManagementReport::create(['manager_id' => $this->expert->id, 'manager_version_id' => $this->expert->published_version_id, 'trigger' => 'diario',
            'period_start' => now()->subDay(), 'period_end' => now(), 'status' => 'ok', 'content' => 'x']);
        expect(app(ManagementTriggers::class)->duePeriodic())->toBe(0);
        expect(SuperviseTurnJob::supervisorsOf([$this->flow->agents['clara']->id], false))->toBe([]);
    });

    // O job roda a verificação.
    $this->flow->driver->push(expertOutput(['propostas' => []]));
    (new ModelExpertRunJob($this->tenant->id, $this->expert->id, ManagementReport::MANUAL))->handle(app(TenantContext::class), app(ModelExpert::class));
    ($this->as)(fn () => expect(ManagementReport::query()->where('trigger', 'manual')->where('manager_id', $this->expert->id)->exists())->toBeTrue());
});

it('painel: cria o especialista, configura, pede a verificação e vê em Gestão', function () {
    $this->withoutVite();
    config(['ane.panel.require_mfa' => false]);
    app(TenantContext::class)->set($this->tenant);
    $base = '/painel/'.$this->tenant->slug;
    $this->actingAs(Panel::user(Role::Admin, [], $this->tenant));

    $this->post($base.'/agentes', ['name' => 'Ciro', 'kind' => 'supervisao', 'level' => 'especialista_modelos', 'avatar_shape' => 'estrela', 'avatar_color' => '#aa3366',
        'provider_model_id' => $this->flow->model->id])->assertRedirect();
    $ciro = Agent::query()->where('name', 'Ciro')->sole();
    expect($ciro->instructions)->toContain('especialista em modelos de IA')->and($ciro->tools)->toBe([])
        ->and(Agent::supervisionSettings($ciro->settings))->toMatchArray(['nivel' => 'especialista_modelos', 'supervisiona' => [], 'relatorio' => 'diario', 'sugerir_modelo' => true]);

    $this->patch($base.'/agentes/'.$ciro->id, ['supervision' => ['relatorio' => 'semanal', 'sugerir_modelo' => false]])->assertSessionHasNoErrors();
    expect(Agent::supervisionSettings($ciro->fresh()->settings))->toMatchArray(['relatorio' => 'semanal', 'sugerir_modelo' => false]);
    $this->patch($base.'/agentes/'.$ciro->id, ['supervision' => ['nivel' => 'supervisor']])->assertSessionHasErrors('supervision.nivel');
    $this->patch($base.'/agentes/'.$this->flow->agents['clara']->id, ['supervision' => ['nivel' => 'especialista_modelos']])->assertStatus(422);

    // Publica sem lista de supervisionados.
    $ciro->forceFill(['prompt' => 'Você é o Ciro.'])->save();
    $this->post($base.'/agentes/'.$ciro->id.'/publicar')->assertSessionHasNoErrors();
    expect($ciro->fresh()->published_version_id)->not->toBeNull();

    Queue::fake();
    $this->post($base.'/agentes/'.$ciro->id.'/relatorio', ['pedido' => 'Vale trocar os atendentes?'])->assertRedirect()->assertSessionHas('status');
    Queue::assertPushed(ModelExpertRunJob::class, fn ($job) => $job->expertId === $ciro->id && $job->trigger === 'manual' && $job->request === 'Vale trocar os atendentes?');

    $this->flow->driver->push(expertOutput());
    ($this->run)();
    app(TenantContext::class)->set($this->tenant);
    $this->get($base.'/gestao?aba=relatorios')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Management/Index')
        ->has('managers', 2)->where('reports.0.manager.name', 'Íris')->has('reports.0.stats.verificacao', 4));
    $this->get($base.'/agentes/'.$ciro->id)->assertOk()->assertInertia(fn (Assert $page) => $page->where('selected.supervision.nivel', 'especialista_modelos')
        ->where('agents', fn ($list) => collect($list)->firstWhere('name', 'Ciro')['level'] === 'especialista_modelos'));
});

it('claude code com o plano pessoal é grave em produção', function () {
    ($this->as)(function () {
        $connection = $this->flow->model->connection;
        $connection->forceFill(['type' => ProviderType::ClaudeCode])->save();
        app()->detectEnvironment(fn () => 'production');
        $agent = $this->flow->agents['bruno']->fresh();
        $problems = app(ModelChecks::class)->modelProblems($agent, $agent->publishedVersion, $this->flow->model->fresh()->load('connection'));
        app()->detectEnvironment(fn () => 'testing');
        expect(array_column($problems, 'codigo'))->toContain('plano_pessoal_em_producao')->not->toContain('sem_preco');
    });
});
