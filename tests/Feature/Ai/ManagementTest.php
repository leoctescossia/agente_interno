<?php

use App\Domain\Ai\Agents\AgentService;
use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Chat\ChatResult;
use App\Domain\Ai\Chat\ChatUsage;
use App\Domain\Ai\Chat\ToolCall;
use App\Domain\Ai\Management\ManagementTriggers;
use App\Domain\Ai\Management\Manager;
use App\Domain\Ai\Management\Models\ManagementProposal;
use App\Domain\Ai\Management\Models\ManagementReport;
use App\Domain\Ai\Management\ProposalFactory;
use App\Domain\Ai\Management\ProposalService;
use App\Domain\Ai\Runtime\Models\Execution;
use App\Domain\Ai\Supervision\Models\AgentFeedback;
use App\Domain\Ai\Supervision\Models\SupervisionReview;
use App\Domain\Ai\Workflows\Models\Workflow;
use App\Domain\Ai\Workflows\WorkflowRepository;
use App\Domain\Ai\Workflows\WorkflowService;
use App\Domain\Conversation\Turn\TurnOrchestrator;
use App\Domain\Knowledge\Models\KnowledgeDocument;
use App\Domain\Panel\Role;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\ManagerRunJob;
use App\Jobs\SuperviseTurnJob;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\AgentFlow;
use Tests\Support\FakeChatDriver;
use Tests\Support\Panel;

function managerOutput(array $over = []): ChatResult
{
    $proposal = fn (array $p) => [...array_fill_keys(['agente', 'novo_prompt', 'modelo', 'contingencia', 'documento_titulo', 'documento_categoria', 'documento_conteudo',
        'parametro', 'valor', 'descricao'], null), ...$p];
    $data = [
        'relatorio' => "## Problemas\nClara errou o prazo de instalação três vezes.",
        'retornos_supervisores' => [['supervisor' => 'marta', 'tipo' => 'sugestao', 'texto' => 'Cite a base na bronca, para o agente aprender a fonte.']],
        'propostas' => [
            $proposal(['tipo' => 'prompt', 'titulo' => 'Prazo de instalação no prompt', 'motivo' => '3 broncas pelo mesmo prazo', 'agente' => 'clara',
                'novo_prompt' => "Você é a Clara.\nA instalação leva até 30 dias: nunca informe outro prazo."]),
            $proposal(['tipo' => 'modelo', 'titulo' => 'Modelo melhor', 'motivo' => 'erros de raciocínio', 'agente' => 'clara', 'modelo' => 'm99']),
            $proposal(['tipo' => 'parametro', 'titulo' => 'Mais histórico', 'motivo' => 'perde o contexto', 'parametro' => 'historico.interacoes', 'valor' => '40']),
            $proposal(['tipo' => 'conhecimento', 'titulo' => 'Prazo na base', 'motivo' => 'faltava', 'documento_titulo' => 'Prazo de instalação',
                'documento_categoria' => 'Instalação!', 'documento_conteudo' => 'A instalação leva até 30 dias.']),
            $proposal(['tipo' => 'parametro', 'titulo' => 'Proibido', 'motivo' => 'x', 'parametro' => 'saida.delay_base_ms', 'valor' => '10']),
        ],
        ...$over,
    ];

    return new ChatResult((string) json_encode($data, JSON_UNESCAPED_UNICODE), '', [], new ChatUsage(input: 3000, output: 600), ChatResult::STOP_END, 'fake-1');
}

beforeEach(function () {
    ['key' => $this->key, 'tenant' => $this->tenant] = $this->makeClient();
    $this->as = fn (Closure $fn) => $this->asTenant($this->tenant, $fn);
    $this->flow = ($this->as)(fn () => AgentFlow::make(agents: ['clara' => ['name' => 'Clara']]));
    [$this->marta, $this->paulo] = ($this->as)(function () {
        $service = app(AgentService::class);
        $marta = $service->create(['key' => 'marta', 'name' => 'Marta', 'kind' => Agent::KIND_SUPERVISION, 'role' => 'Supervisora', 'prompt' => 'Você é a supervisora.',
            'provider_model_id' => $this->flow->model->id, 'settings' => ['supervisiona' => [$this->flow->agents['clara']->id]]]);
        $service->publish($marta, 'teste');
        $paulo = $service->create(['key' => 'paulo', 'name' => 'Paulo', 'kind' => Agent::KIND_SUPERVISION, 'role' => 'Gerente', 'prompt' => 'Você é o gerente.',
            'provider_model_id' => $this->flow->model->id, 'settings' => ['nivel' => 'gerente', 'supervisiona' => [$marta->id], 'repeticao' => 2]]);
        $service->publish($paulo, 'teste');

        return [$marta->fresh(), $paulo->fresh()];
    });
    $this->run = fn (string $trigger = ManagementReport::MANUAL, ?string $focus = null) => ($this->as)(fn () => app(Manager::class)->run($this->paulo->fresh(), $trigger, $focus));
});

it('o gerente escreve o relatório, orienta a supervisora e só guarda propostas válidas', function () {
    $this->flow->driver->push(managerOutput());
    $report = ($this->run)();

    ($this->as)(function () use ($report) {
        expect($report->status)->toBe('ok')->and($report->content)->toContain('Clara errou')->and($report->cost_micros)->toBeGreaterThan(0);
        $feedback = AgentFeedback::query()->sole();
        expect($feedback->agent_id)->toBe($this->marta->id)->and($feedback->from_agent_id)->toBe($this->paulo->id)->and($feedback->active)->toBeTrue();

        $kinds = ManagementProposal::query()->orderBy('kind')->pluck('kind')->all();
        expect($kinds)->toBe(['conhecimento', 'parametro', 'prompt'])
            ->and(collect($report->stats['propostas_descartadas'])->pluck('motivo')->implode(' | '))->toContain('referência de modelo inválida')->toContain('saida.delay_base_ms');
        $knowledge = ManagementProposal::query()->where('kind', 'conhecimento')->sole();
        expect($knowledge->payload['category'])->toBe('geral');
        $prompt = ManagementProposal::query()->where('kind', 'prompt')->sole();
        expect($prompt->target_agent_id)->toBe($this->flow->agents['clara']->id)->and($prompt->before['version_id'])->toBe($this->flow->agents['clara']->published_version_id);

        $brief = $this->flow->driver->requests[0]['request']->messages[0]->text;
        expect($brief)->toContain('Clara (`clara`)')->toContain('m1')->toContain('historico.interacoes');
    });

    // Uma segunda análise não duplica propostas pendentes.
    $this->flow->driver->push(managerOutput());
    $second = ($this->run)();
    ($this->as)(fn () => expect(ManagementProposal::query()->where('kind', 'prompt')->count())->toBe(1)
        ->and(collect($second->stats['propostas_descartadas'])->pluck('motivo')->implode(' | '))->toContain('pendente igual'));
});

it('aprovar aplica: prompt vira versão publicada, parâmetro vira versão do fluxo, item entra na base; alvo mudado fica obsoleto', function () {
    $this->flow->driver->push(managerOutput());
    ($this->run)();

    ($this->as)(function () {
        $service = app(ProposalService::class);
        $clara = $this->flow->agents['clara']->fresh();
        $before = $clara->publishedVersion->version;

        $prompt = ManagementProposal::query()->where('kind', 'prompt')->sole();
        $service->approve($prompt, 'painel:ana@x', ['prompt' => "Você é a Clara.\nPrazo: até 30 dias."]);
        $clara->refresh();
        expect($prompt->fresh()->status)->toBe(ManagementProposal::APPLIED)
            ->and($clara->publishedVersion->version)->toBe($before + 1)
            ->and($clara->publishedVersion->prompt)->toBe("Você é a Clara.\nPrazo: até 30 dias.")
            ->and($clara->prompt_mode)->toBe(Agent::MODE_MANUAL);
        expect(fn () => $service->approve($prompt->fresh(), 'painel:ana@x'))->toThrow(ValidationException::class);

        $param = ManagementProposal::query()->where('kind', 'parametro')->sole();
        $service->approve($param, 'painel:ana@x');
        $repo = app(WorkflowRepository::class);
        expect($param->fresh()->status)->toBe(ManagementProposal::APPLIED)
            ->and($repo->parameters($repo->activeVersion())->values['historico.interacoes'])->toBe(40);

        $knowledge = ManagementProposal::query()->where('kind', 'conhecimento')->sole();
        $service->approve($knowledge, 'painel:ana@x');
        expect($knowledge->fresh()->status)->toBe(ManagementProposal::APPLIED)
            ->and(KnowledgeDocument::query()->where('title', 'Prazo de instalação')->exists())->toBeTrue();

        // Proposta feita sobre uma versão que já mudou: obsoleta, sem publicar nada.
        $stale = ManagementProposal::create(['manager_id' => $this->paulo->id, 'kind' => 'prompt', 'target_agent_id' => $clara->id, 'title' => 't', 'rationale' => 'r',
            'payload' => ['prompt' => 'outro'], 'before' => ['version_id' => 'antiga', 'prompt' => 'x'], 'status' => 'pendente']);
        $service->approve($stale, 'painel:ana@x');
        expect($stale->fresh()->status)->toBe(ManagementProposal::STALE)->and($clara->fresh()->publishedVersion->version)->toBe($before + 1);

        // Rascunho com alterações não publicadas: recusa aprovar para não publicar junto.
        $draft = ManagementProposal::create(['manager_id' => $this->paulo->id, 'kind' => 'prompt', 'target_agent_id' => $clara->id, 'title' => 't', 'rationale' => 'r',
            'payload' => ['prompt' => 'outro'], 'before' => ['version_id' => $clara->fresh()->published_version_id, 'prompt' => 'x'], 'status' => 'pendente']);
        $clara->fresh()->forceFill(['role' => 'mudou no rascunho'])->save();
        expect(fn () => $service->approve($draft, 'painel:ana@x'))->toThrow(ValidationException::class);
        expect($draft->fresh()->status)->toBe(ManagementProposal::PENDING);

        $service->reject($draft, 'painel:ana@x', 'Não agora');
        expect($draft->fresh()->status)->toBe(ManagementProposal::REJECTED)->and($draft->fresh()->decision_note)->toBe('Não agora');
    });
});

it('gatilho de erro repetido e relatório periódico', function () {
    $this->flow->driver->push(AgentFlow::out(['mensagens' => ['ok']]));
    $id = $this->postMessage($this->key, $this->messagePayload(['text' => 'oi', 'message_id' => 'm1']))->json('turn_id');
    $this->travel(5)->seconds();
    ($this->as)(fn () => app(TurnOrchestrator::class)->run($id));
    Queue::fake();
    ($this->as)(function () {
        $execution = Execution::query()->sole();
        $clara = $this->flow->agents['clara'];
        $triggers = app(ManagementTriggers::class);
        $make = fn () => SupervisionReview::create(['supervisor_id' => $this->marta->id, 'supervisor_version_id' => $this->marta->published_version_id,
            'conversation_id' => $execution->conversation_id, 'turn_id' => $execution->turn_id, 'execution_id' => tap($execution->replicate())->save()->id, 'status' => 'ok', 'verdict' => 'grave', 'score' => 3, 'summary' => 's',
            'correction_status' => 'nenhuma']);
        $scold = function () use ($make, $clara, $triggers) {
            $review = $make();
            AgentFeedback::create(['agent_id' => $clara->id, 'from_agent_id' => $this->marta->id, 'review_id' => $review->id, 'kind' => 'bronca', 'text' => 'prazo errado', 'active' => true]);
            $triggers->afterReview($review);
        };

        $scold();
        Queue::assertNotPushed(ManagerRunJob::class);
        $scold();
        Queue::assertPushed(ManagerRunJob::class, fn ($job) => $job->trigger === 'repeticao' && $job->focusAgentId === $clara->id && $job->managerId === $this->paulo->id);

        // Já analisado nas últimas 24 h: não aciona de novo.
        ManagementReport::create(['manager_id' => $this->paulo->id, 'manager_version_id' => $this->paulo->published_version_id, 'trigger' => 'repeticao',
            'focus_agent_id' => $clara->id, 'period_start' => now()->subDays(7), 'period_end' => now(), 'status' => 'ok', 'content' => 'x']);
        Queue::fake();
        $scold();
        Queue::assertNotPushed(ManagerRunJob::class);

        expect($triggers->duePeriodic())->toBe(1);
        ManagementReport::create(['manager_id' => $this->paulo->id, 'manager_version_id' => $this->paulo->published_version_id, 'trigger' => 'diario',
            'period_start' => now()->subDay(), 'period_end' => now(), 'status' => 'ok', 'content' => 'x']);
        expect($triggers->duePeriodic())->toBe(0);
    });
    Queue::fake();
    $this->artisan('ane:gestao:relatorios')->assertSuccessful();
});

it('o gerente não revisa turnos e a supervisora recebe as orientações dele', function () {
    $this->flow->driver->push(managerOutput(['propostas' => []]));
    ($this->run)();

    $this->flow->driver->push(AgentFlow::out(['mensagens' => ['Leva 30 dias.']]));
    $id = $this->postMessage($this->key, $this->messagePayload(['text' => 'prazo?', 'message_id' => 'm1']))->json('turn_id');
    $this->travel(5)->seconds();
    ($this->as)(fn () => app(TurnOrchestrator::class)->run($id));

    ($this->as)(function () {
        $execution = Execution::query()->sole();
        expect(array_map(fn ($a) => $a->id, SuperviseTurnJob::supervisorsFor($execution)))->toBe([$this->marta->id]);
    });
    $this->flow->driver->push(new ChatResult((string) json_encode(['avaliacao' => 'ok', 'nota' => 9, 'resumo' => 'bom', 'retornos' => [], 'correcao_cliente' => null]), '', [],
        new ChatUsage(input: 10, output: 10), ChatResult::STOP_END, 'fake-1'));
    foreach (Queue::pushed(SuperviseTurnJob::class) as $job) {
        app()->call([$job, 'handle']);
    }
    $brief = collect($this->flow->driver->requests)->last()['request']->messages[0]->text;
    expect($brief)->toContain('Orientações da gerência')->toContain('Cite a base na bronca');
});

it('painel: cria gerente, aprova e recusa propostas, lê relatórios e pede um relatório', function () {
    $this->withoutVite();
    config(['ane.panel.require_mfa' => false]);
    app(TenantContext::class)->set($this->tenant);
    $this->flow->driver->push(managerOutput());
    ($this->run)();
    app(TenantContext::class)->set($this->tenant);
    $base = '/painel/'.$this->tenant->slug;

    $this->actingAs(Panel::user(Role::Admin, [], $this->tenant));
    $this->post($base.'/agentes', ['name' => 'Rita', 'kind' => 'supervisao', 'level' => 'gerente', 'avatar_shape' => 'estrela', 'avatar_color' => '#aa3366'])->assertRedirect();
    $rita = Agent::query()->where('name', 'Rita')->sole();
    expect($rita->instructions)->toContain('cuidar da qualidade da operação');
    expect(Agent::supervisionSettings($rita->settings))->toMatchArray(['nivel' => 'gerente', 'supervisiona' => [$this->marta->id], 'relatorio' => 'diario'])
        ->and(Agent::supervisionSettings($rita->settings)['permissoes'])->toBe(Agent::DEFAULT_MANAGER_PERMISSIONS);
    $this->patch($base.'/agentes/'.$rita->id, ['supervision' => ['supervisiona' => [$this->flow->agents['clara']->id]]])->assertSessionHasErrors('supervision.supervisiona.0');
    $this->patch($base.'/agentes/'.$rita->id, ['supervision' => ['permissoes' => ['prompt'], 'relatorio' => 'semanal', 'repeticao' => 5]])->assertSessionHasNoErrors();
    expect(Agent::supervisionSettings($rita->fresh()->settings))->toMatchArray(['permissoes' => ['prompt'], 'relatorio' => 'semanal', 'repeticao' => 5]);

    $this->get($base.'/gestao')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Management/Index')
        ->where('pendingCount', 3)->where('pendingProposals', 3)->has('proposals', 3)->has('managers', 1)->where('canDecide', true));
    $prompt = ManagementProposal::query()->where('kind', 'prompt')->sole();
    $this->get($base.'/gestao')->assertInertia(fn (Assert $page) => $page->where('proposals', fn ($list) => collect($list)->firstWhere('kind', 'prompt')['diff'] !== null));
    $this->get($base.'/gestao?aba=relatorios')->assertOk()->assertInertia(fn (Assert $page) => $page->has('reports', 1)->where('reports.0.manager.name', 'Paulo'));

    $this->post($base.'/gestao/propostas/'.$prompt->id.'/aprovar')->assertRedirect()->assertSessionHas('status');
    expect($prompt->fresh()->status)->toBe('aplicada')->and($prompt->fresh()->decided_by)->toStartWith('painel:');
    $param = ManagementProposal::query()->where('kind', 'parametro')->sole();
    $this->post($base.'/gestao/propostas/'.$param->id.'/recusar', ['note' => 'Histórico maior custa caro'])->assertRedirect();
    expect($param->fresh()->status)->toBe('recusada');

    Queue::fake();
    $this->post($base.'/agentes/'.$this->paulo->id.'/relatorio')->assertRedirect()->assertSessionHas('status');
    Queue::assertPushed(ManagerRunJob::class, fn ($job) => $job->trigger === 'manual');
    $this->post($base.'/agentes/'.$this->marta->id.'/relatorio')->assertSessionHas('error');

    $this->actingAs(Panel::user(Role::Operador, [], $this->tenant));
    $knowledge = ManagementProposal::query()->where('kind', 'conhecimento')->sole();
    $this->post($base.'/gestao/propostas/'.$knowledge->id.'/aprovar')->assertForbidden();
    $this->get($base.'/gestao')->assertOk()->assertInertia(fn (Assert $page) => $page->where('canDecide', false));
});

it('gerente com editar_fluxos: cria uma cópia do fluxo ativo, propõe ativar e a aprovação publica e ativa', function () {
    ($this->as)(function () {
        $settings = [...$this->paulo->settings, 'permissoes' => ['prompt', 'editar_fluxos']];
        $this->paulo->forceFill(['settings' => $settings])->save();
        app(AgentService::class)->publish($this->paulo->fresh(), 'teste');
    });
    $active = $this->flow->workflow;
    $graph = $active->graph;
    $graph['nodes'] = array_map(fn ($n) => [...$n, 'position' => ['x' => 0, 'y' => 0]], $graph['nodes']); // sem posições: o sistema arruma

    $this->flow->driver
        ->push(FakeChatDriver::text('', toolCalls: [new ToolCall('t1', 'ver_fluxo', ['fluxo_id' => null])]))
        ->push(FakeChatDriver::text('', toolCalls: [
            new ToolCall('t2', 'salvar_fluxo', ['fluxo_id' => $active->id, 'nome' => 'x', 'grafo' => '{}']),
            new ToolCall('t3', 'salvar_fluxo', ['fluxo_id' => null, 'nome' => 'Atendimento v2', 'grafo' => json_encode($graph)]),
        ]))
        ->push(function ($request) {
            $saved = collect($request->messages)->filter(fn ($m) => $m->role === 'tool')->map(fn ($m) => json_decode($m->text, true))->firstWhere('salvo', true);

            return managerOutput(['propostas' => [array_merge(array_fill_keys(['agente', 'novo_prompt', 'modelo', 'contingencia', 'documento_titulo', 'documento_categoria',
                'documento_conteudo', 'parametro', 'valor', 'descricao'], null), ['tipo' => 'ativar_fluxo', 'titulo' => 'Novo fluxo', 'motivo' => 'mais simples', 'fluxo_id' => $saved['fluxo_id']])]]);
        });
    $report = ($this->run)(ManagementReport::MANUAL);

    ($this->as)(function () use ($report, $active) {
        expect($report->status)->toBe('ok');
        $tools = collect($this->flow->driver->requests[0]['request']->tools)->pluck('name')->all();
        expect($tools)->toContain('ver_fluxo')->toContain('salvar_fluxo');
        $results = collect($this->flow->driver->requests[2]['request']->messages)->filter(fn ($m) => $m->role === 'tool')->map(fn ($m) => json_decode($m->text, true))->values();
        expect($results[1]['erro'])->toContain('só edita os seus')
            ->and($results[2]['problemas'])->toBe([]);

        $copy = Workflow::query()->where('managed_by_agent_id', $this->paulo->id)->sole();
        expect($copy->active)->toBeFalse()->and($copy->published_version_id)->toBeNull()
            ->and(collect($copy->graph['nodes'])->pluck('position.x')->unique()->count())->toBeGreaterThan(1);

        $proposal = ManagementProposal::query()->where('kind', 'ativar_fluxo')->sole();
        expect($proposal->before['workflow_id'])->toBe($active->id);

        // Rascunho mudou depois da proposta: obsoleta.
        $graph = $copy->graph;
        $graph['stages'][0]['label'] = 'Outro nome';
        app(WorkflowService::class)->saveDraft($copy, $graph);
        app(ProposalService::class)->approve($proposal, 'painel:ana@x');
        expect($proposal->fresh()->status)->toBe(ManagementProposal::STALE);

        // Nova proposta sobre o rascunho atual: aprovar publica e ativa.
        $fresh = ManagementProposal::create([...$proposal->only(['manager_id', 'kind', 'title', 'rationale', 'before']), 'status' => 'pendente',
            'payload' => [...$proposal->payload, 'graph_sha' => ProposalFactory::graphSha($copy->fresh()->graph)]]);
        app(ProposalService::class)->approve($fresh, 'painel:ana@x');
        expect($fresh->fresh()->status)->toBe(ManagementProposal::APPLIED)
            ->and($copy->fresh()->active)->toBeTrue()->and($active->fresh()->active)->toBeFalse();
    });
});

it('sem editar_fluxos o gerente não recebe as ferramentas nem pode propor ativar fluxo', function () {
    $this->flow->driver->push(managerOutput(['propostas' => [array_merge(array_fill_keys(['agente', 'novo_prompt', 'modelo', 'contingencia', 'documento_titulo',
        'documento_categoria', 'documento_conteudo', 'parametro', 'valor', 'descricao'], null), ['tipo' => 'ativar_fluxo', 'titulo' => 't', 'motivo' => 'm', 'fluxo_id' => 'x'])]]));
    $report = ($this->run)();
    ($this->as)(function () use ($report) {
        expect(collect($this->flow->driver->requests[0]['request']->tools)->pluck('name')->all())->not->toContain('salvar_fluxo')
            ->and(ManagementProposal::query()->count())->toBe(0)
            ->and(collect($report->stats['propostas_descartadas'])->pluck('motivo')->implode(' '))->toContain('não permitido');
    });
});
