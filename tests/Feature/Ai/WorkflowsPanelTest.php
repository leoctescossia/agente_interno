<?php

use App\Domain\Ai\Runtime\Models\Execution;
use App\Domain\Ai\Runtime\Models\ExecutionStep;
use App\Domain\Ai\Workflows\Models\Workflow;
use App\Domain\Ai\Workflows\Models\WorkflowVersion;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Conversation\Turn\TurnCancellation;
use App\Domain\Conversation\Turn\TurnOrchestrator;
use App\Domain\Memory\Models\StateEvent;
use App\Domain\Panel\Models\AuditLog;
use App\Domain\Panel\Role;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\DryRunTurnJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\AgentFlow;
use Tests\Support\FakeLlmProvider as Fake;
use Tests\Support\MediaScenario;
use Tests\Support\Panel;
use Tests\Support\SyntheticMedia as S;

beforeEach(function () {
    $this->withoutVite();
    config(['ane.panel.require_mfa' => false]);
    ['tenant' => $this->tenant, 'key' => $this->key] = $this->makeClient();
    app(TenantContext::class)->set($this->tenant);
    $this->flow = AgentFlow::make();
    $this->base = '/painel/'.$this->tenant->slug;
    $this->admin = Panel::user(Role::Admin, tenant: $this->tenant);
    $this->reader = Panel::user(Role::Leitura, tenant: $this->tenant);
});

it('lista os fluxos e cria um novo com o grafo inicial', function () {
    $this->actingAs($this->admin)->get("{$this->base}/fluxos")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Workflows/Index')
            ->has('workflows', 1)
            ->where('workflows.0.active', true)
            ->where('workflows.0.version', 1)
            ->where('workflows.0.agents', 2));

    $this->actingAs($this->admin)->post("{$this->base}/fluxos", ['name' => 'Pós-venda'])->assertRedirect();
    $created = Workflow::query()->where('name', 'Pós-venda')->sole();
    expect(array_column($created->graph['nodes'], 'type'))->toBe(['gatilho', 'resposta'])
        ->and($created->active)->toBeFalse()
        ->and(AuditLog::query()->where('action', 'create_workflow')->count())->toBe(1);

    $this->actingAs($this->reader)->post("{$this->base}/fluxos", ['name' => 'X'])->assertForbidden();
});

it('abre o editor com agentes, problemas e versões', function () {
    $this->actingAs($this->reader)->get("{$this->base}/fluxos/{$this->flow->workflow->id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Workflows/Editor')
            ->where('workflow.active', true)
            ->where('workflow.draftChanged', false)
            ->has('workflow.graph.nodes', 4)
            ->has('agents', 2)
            ->where('problems', [])
            ->has('versions', 1)
            ->where('canEdit', false));
});

it('salva o rascunho pelo autosave e devolve os problemas na hora', function () {
    $url = "{$this->base}/fluxos/{$this->flow->workflow->id}";
    $graph = $this->flow->workflow->graph;
    $graph['nodes'][] = ['id' => 'cond', 'type' => 'condicao', 'position' => ['x' => 10, 'y' => 20], 'data' => ['regras' => []]];

    $this->actingAs($this->admin)->putJson($url, ['graph' => $graph])->assertOk()
        ->assertJsonPath('draftChanged', true)
        ->assertJsonFragment(['node' => 'cond', 'message' => 'A condição não tem regras.']);
    expect(collect($this->flow->workflow->fresh()->graph['nodes'])->firstWhere('id', 'cond'))->not->toBeNull();

    $this->actingAs($this->reader)->putJson($url, ['graph' => $graph])->assertForbidden();
});

it('não publica com problemas; publica, ativa, restaura versão e arquiva', function () {
    $url = "{$this->base}/fluxos/{$this->flow->workflow->id}";
    $graph = $this->flow->workflow->graph;
    $broken = $graph;
    $broken['nodes'][] = ['id' => 'solto', 'type' => 'condicao', 'position' => ['x' => 0, 'y' => 0], 'data' => []];
    $this->actingAs($this->admin)->putJson($url, ['graph' => $broken])->assertOk();

    $this->actingAs($this->admin)->post("{$url}/publicar")->assertSessionHas('error');
    expect(WorkflowVersion::query()->count())->toBe(1);

    $graph['stages'][] = ['key' => 'fechamento', 'label' => 'Fechamento', 'description' => '', 'color' => '#000000'];
    $this->actingAs($this->admin)->putJson($url, ['graph' => $graph])->assertOk()->assertJsonPath('problems', []);
    $this->actingAs($this->admin)->post("{$url}/publicar", ['notes' => 'nova etapa'])->assertSessionHas('status');
    $v2 = WorkflowVersion::query()->where('version', 2)->sole();
    expect($v2->notes)->toBe('nova etapa')->and($this->flow->workflow->fresh()->published_version_id)->toBe($v2->id);

    // Segundo fluxo: publicar e ativar desativa o primeiro.
    $this->actingAs($this->admin)->post("{$this->base}/fluxos", ['name' => 'Outro']);
    $other = Workflow::query()->where('name', 'Outro')->sole();
    $this->actingAs($this->admin)->post("{$this->base}/fluxos/{$other->id}/ativar")->assertSessionHas('error');
    $this->actingAs($this->admin)->put("{$this->base}/fluxos/{$other->id}", ['graph' => $graph]);
    $this->actingAs($this->admin)->post("{$this->base}/fluxos/{$other->id}/publicar");
    $this->actingAs($this->admin)->post("{$this->base}/fluxos/{$other->id}/ativar")->assertSessionHas('status');
    expect($other->fresh()->active)->toBeTrue()->and($this->flow->workflow->fresh()->active)->toBeFalse();

    $v1 = WorkflowVersion::query()->where('workflow_id', $this->flow->workflow->id)->where('version', 1)->sole();
    $this->actingAs($this->admin)->get("{$url}?versao={$v1->id}")
        ->assertInertia(fn (Assert $page) => $page->where('viewing.version', 1));
    $this->actingAs($this->admin)->post("{$url}/versoes/{$v1->id}/restaurar")->assertRedirect($url);
    expect(count($this->flow->workflow->fresh()->graph['stages']))->toBe(3);

    $this->actingAs($this->admin)->delete("{$this->base}/fluxos/{$other->id}")->assertSessionHas('error');
    $this->actingAs($this->admin)->delete($url)->assertRedirect("{$this->base}/fluxos");
    expect($this->flow->workflow->fresh()->archived_at)->not->toBeNull();
});

it('mostra execuções com passos, eventos e mensagens do cliente, filtra e reexecuta em teste', function () {
    Queue::fake();
    $this->flow->driver->push(AgentFlow::out(['acao' => 'transferir', 'transferir_para' => 'especialista', 'mensagens' => [], 'resumo_para_proximo' => 'quer proposta']));
    $this->flow->driver->push(AgentFlow::out(['etapa' => 'proposta', 'mensagens' => ['Vou montar sua proposta.']], reasoning: 'calculando'));
    $turnId = $this->postMessage($this->key, $this->messagePayload(['text' => 'quero proposta']))->json('turn_id');
    $this->travel(5)->seconds();
    $execution = $this->asTenant($this->tenant, function () use ($turnId) {
        app(TurnOrchestrator::class)->run($turnId);

        return Execution::query()->sole();
    });

    $this->actingAs($this->reader)->get("{$this->base}/execucoes/{$execution->id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Executions/Index')
            ->has('executions', 1)
            ->where('executions.0.preview', 'Vou montar sua proposta.')
            ->where('executions.0.agent', 'especialista')
            ->where('executions.0.transfers', 1)
            ->where('selected.incoming.0.text', 'quero proposta')
            ->has('selected.steps', 3)
            ->where('selected.steps.1.reasoning', 'calculando')
            ->has('selected.graph.nodes', 4)
            ->where('selected.output.mensagens.0', 'Vou montar sua proposta.')
            ->where('canRerun', false)
            ->etc());

    $this->actingAs($this->admin)->get("{$this->base}/execucoes?status=falhou")
        ->assertInertia(fn (Assert $page) => $page->has('executions', 0));
    $this->actingAs($this->admin)->get("{$this->base}/execucoes?agente=especialista&teste=0")
        ->assertInertia(fn (Assert $page) => $page->has('executions', 1));

    $this->actingAs($this->reader)->post("{$this->base}/execucoes/{$execution->id}/reexecutar")->assertForbidden();
    $this->actingAs($this->admin)->post("{$this->base}/execucoes/{$execution->id}/reexecutar")->assertSessionHas('status');
    $dry = $this->asTenant($this->tenant, fn () => Turn::query()->where('dry_run', true)->sole());
    expect($dry->dry_run_of)->toBe($turnId)->and($dry->workflow_version_id)->toBe($execution->workflow_version_id);
    Queue::assertPushed(DryRunTurnJob::class);
});

it('execuções de outro tenant não aparecem nem abrem', function () {
    $this->flow->driver->push(AgentFlow::out());
    $turnId = $this->postMessage($this->key, $this->messagePayload())->json('turn_id');
    $this->travel(5)->seconds();
    $execution = $this->asTenant($this->tenant, function () use ($turnId) {
        app(TurnOrchestrator::class)->run($turnId);

        return Execution::query()->sole();
    });

    ['tenant' => $other] = $this->makeClient();
    $stranger = Panel::user(Role::Admin, tenant: $other);
    $this->actingAs($stranger)->get("/painel/{$other->slug}/execucoes")->assertInertia(fn (Assert $page) => $page->has('executions', 0));
    $this->actingAs($stranger)->get("/painel/{$other->slug}/execucoes/{$execution->id}")->assertNotFound();
});

it('o editor e a lista de fluxos mostram as execuções do fluxo; mensagens sem fluxo aparecem no histórico', function () {
    $this->flow->driver->push(AgentFlow::out(['mensagens' => ['Oi, tudo bem?']]));
    $turnId = $this->postMessage($this->key, $this->messagePayload(['text' => 'oi']))->json('turn_id');
    $this->travel(5)->seconds();
    $this->asTenant($this->tenant, fn () => app(TurnOrchestrator::class)->run($turnId));

    $this->actingAs($this->admin)->get("{$this->base}/fluxos/{$this->flow->workflow->id}")
        ->assertInertia(fn (Assert $page) => $page->component('Workflows/Editor')
            ->has('executions', 1)
            ->where('executions.0.status', 'ok')
            ->where('executions.0.version', 1)
            ->where('executions.0.preview', 'Oi, tudo bem?')
            ->etc());
    $this->actingAs($this->admin)->get("{$this->base}/fluxos")
        ->assertInertia(fn (Assert $page) => $page->where('workflows.0.runs24h', 1)->where('workflows.0.lastRunAt', fn ($v) => is_string($v)));

    // Sem fluxo ativo a mensagem falha antes de rodar: não vira execução, mas aparece com o motivo.
    $this->asTenant($this->tenant, fn () => $this->flow->workflow->forceFill(['active' => false])->save());
    $second = $this->postMessage($this->key, $this->messagePayload(['text' => 'alguém aí?']))->json('turn_id');
    $this->travel(5)->seconds();
    $this->asTenant($this->tenant, fn () => app(TurnOrchestrator::class)->run($second));

    $this->actingAs($this->admin)->get("{$this->base}/execucoes")
        ->assertInertia(fn (Assert $page) => $page->has('executions', 1)
            ->has('unrun', 1)
            ->where('unrun.0.text', 'alguém aí?')
            ->where('unrun.0.error', fn ($e) => str_contains($e, 'Nenhum fluxo ativo'))
            ->etc());
});

it('a conversa de teste do agente no fluxo ativo passa sempre pelo fluxo, com o rascunho dele', function () {
    Queue::fake();
    $agent = $this->flow->agents['recepcao'];
    $url = "{$this->base}/agentes/{$agent->id}/testes-fluxo";
    $this->asTenant($this->tenant, fn () => $agent->forceFill(['prompt' => 'RASCUNHO-NOVO: peça a fatura.'])->save());
    $this->flow->driver->push(AgentFlow::out(['mensagens' => ['Recebi sua fatura!']]));

    $this->actingAs($this->admin)->getJson($url)->assertOk()->assertJsonPath('flow.includesAgent', true);

    $this->actingAs($this->reader)->post($url, ['text' => 'oi'])->assertForbidden();
    $state = $this->actingAs($this->admin)->post($url, ['text' => 'segue a fatura'])->assertOk()
        ->assertJsonPath('flow.includesAgent', true)
        ->assertJsonPath('flow.version', 1)
        ->assertJsonPath('waiting', true)
        ->json();
    expect($state['conversationKey'])->toStartWith('simulador:');

    $turn = $this->asTenant($this->tenant, fn () => Turn::query()->sole());
    $this->travel(5)->seconds();
    $this->asTenant($this->tenant, fn () => app(TurnOrchestrator::class)->run($turn->id));

    $after = $this->actingAs($this->admin)->getJson("{$url}/{$state['conversationKey']}")->assertOk()
        ->assertJsonPath('waiting', false)
        ->assertJsonPath('executionStatus', 'ok')
        ->assertJsonPath('reviews', [])
        ->assertJsonPath('reviewPending', false)
        ->json();
    expect(collect($after['messages'])->pluck('text')->all())->toBe(['segue a fatura', 'Recebi sua fatura!']);
    // O agente testado rodou com o rascunho; o passo fica sem versão publicada.
    expect($this->flow->driver->requests[0]['request']->system)->toContain('RASCUNHO-NOVO')
        ->and($this->asTenant($this->tenant, fn () => ExecutionStep::query()->where('agent_id', $agent->id)->value('agent_version_id')))->toBeNull();

    // Cliente real (fora do simulador), mesmo pedindo rascunho no contexto: versão publicada.
    $this->flow->driver->push(AgentFlow::out(['mensagens' => ['Oi!']]));
    $real = $this->postMessage($this->key, $this->messagePayload(['text' => 'oi', 'context' => ['rascunho_agente' => $agent->id]]))->json('turn_id');
    $this->travel(5)->seconds();
    $this->asTenant($this->tenant, fn () => app(TurnOrchestrator::class)->run($real));
    expect($this->flow->driver->requests[1]['request']->system)->not->toContain('RASCUNHO-NOVO');
    $this->actingAs($this->admin)->get("{$this->base}/fluxos/{$this->flow->workflow->id}")
        ->assertInertia(fn (Assert $page) => $page->has('executions', 2)->etc());

    // Mesma conversa continua com a chave; chave inválida não abre; sem fluxo ativo avisa.
    $this->actingAs($this->admin)->getJson("{$url}/qualquer-coisa")->assertNotFound();
    $this->asTenant($this->tenant, fn () => $this->flow->workflow->forceFill(['active' => false])->save());
    $this->actingAs($this->admin)->postJson($url, ['text' => 'oi', 'chave' => $state['conversationKey']])->assertStatus(422)
        ->assertJsonPath('errors.text.0', fn ($m) => str_contains($m, 'Nenhum fluxo ativo'));
});

it('agente com chave longa muda a etapa e o turno é confirmado (sem repetir o fluxo)', function () {
    ['tenant' => $tenant, 'key' => $key] = $this->makeClient();
    $flow = $this->asTenant($tenant, fn () => AgentFlow::make(agents: ['mariana_atendente_senior' => [], 'especialista' => []]));
    $flow->driver->push(AgentFlow::out(['etapa' => 'proposta', 'mensagens' => ['Oi!']]));
    $turnId = $this->postMessage($key, $this->messagePayload(['text' => 'oi']))->json('turn_id');
    $this->travel(5)->seconds();
    $this->asTenant($tenant, fn () => app(TurnOrchestrator::class)->run($turnId));

    $turn = $this->asTenant($tenant, fn () => Turn::query()->find($turnId));
    expect($turn->status->value)->toBe('committed')
        ->and($this->asTenant($tenant, fn () => StateEvent::query()->where('turn_id', $turnId)->where('path', 'core.etapa')->value('origin')))->toBe('mariana_atendente_senior');
});

it('falha ao gravar o resultado do turno conta como falha, com espera, e não roda o fluxo de novo na hora', function () {
    $this->flow->driver->push(AgentFlow::out(['etapa' => 'proposta', 'mensagens' => ['Oi!']]));
    $turnId = $this->postMessage($this->key, $this->messagePayload(['text' => 'oi']))->json('turn_id');
    $this->travel(5)->seconds();
    // O banco passa a recusar eventos de estado (desfeito no fim do teste, que roda numa transação).
    DB::statement('ALTER TABLE state_events ADD CONSTRAINT teste_recusa CHECK (false) NOT VALID');
    $this->asTenant($this->tenant, fn () => app(TurnOrchestrator::class)->run($turnId));

    $turn = $this->asTenant($this->tenant, fn () => Turn::query()->find($turnId));
    expect($turn->failures)->toBe(1)
        ->and($turn->error)->toContain('teste_recusa')
        ->and($turn->status->value)->not->toBe('processing')
        ->and($turn->readyAt()->isFuture())->toBeTrue(); // espera o backoff
});

it('parar na conversa de teste pelo fluxo: antes de rodar descarta na hora; rodando, não responde', function () {
    Queue::fake();
    $agent = $this->flow->agents['recepcao'];
    $url = "{$this->base}/agentes/{$agent->id}/testes-fluxo";

    // 1) Ainda juntando mensagens: descarta na hora, o fluxo nem roda.
    $key = $this->actingAs($this->admin)->post($url, ['text' => 'oi'])->json('conversationKey');
    $this->actingAs($this->reader)->postJson("{$url}/{$key}/parar")->assertForbidden();
    $this->actingAs($this->admin)->postJson("{$url}/{$key}/parar")->assertOk()->assertJsonPath('stopped', true)->assertJsonPath('waiting', false);
    $first = $this->asTenant($this->tenant, fn () => Turn::query()->sole());
    expect($first->status->value)->toBe('discarded');
    $this->travel(5)->seconds();
    $this->asTenant($this->tenant, fn () => app(TurnOrchestrator::class)->run($first->id));
    expect($this->asTenant($this->tenant, fn () => Execution::query()->count()))->toBe(0);

    // 2) Parada pedida enquanto o modelo respondia: a execução fica descartada e nada é entregue.
    $this->flow->driver->push(function () {
        TurnCancellation::request($this->asTenant($this->tenant, fn () => Turn::query()->where('status', 'processing')->sole()->id));

        return AgentFlow::out(['mensagens' => ['não deveria sair']]);
    });
    $this->actingAs($this->admin)->post($url, ['text' => 'de novo', 'chave' => $key])->assertOk();
    $second = $this->asTenant($this->tenant, fn () => Turn::query()->where('id', '!=', $first->id)->sole());
    $this->travel(5)->seconds();
    $this->asTenant($this->tenant, fn () => app(TurnOrchestrator::class)->run($second->id));

    $state = $this->actingAs($this->admin)->getJson("{$url}/{$key}")->assertOk()->assertJsonPath('waiting', false)->assertJsonPath('executionStatus', 'descartada')->json();
    expect(collect($state['messages'])->where('direction', 'out'))->toBeEmpty()
        ->and($second->fresh()->status->value)->toBe('committed')
        ->and($this->flow->driver->requests)->toHaveCount(1);
});

it('parada pedida antes de um passo encerra o fluxo sem chamar o modelo nem seguir a saída de erro', function () {
    $turnId = $this->postMessage($this->key, $this->messagePayload(['text' => 'oi']))->json('turn_id');
    TurnCancellation::request($turnId);
    $this->travel(5)->seconds();
    $this->asTenant($this->tenant, fn () => app(TurnOrchestrator::class)->run($turnId));

    $execution = $this->asTenant($this->tenant, fn () => Execution::query()->sole());
    expect($execution->status)->toBe('descartada')
        ->and($this->flow->driver->requests)->toBeEmpty();
});

it('parar na conversa direta com o agente não guarda a resposta', function () {
    $agent = $this->flow->agents['recepcao'];
    $requestId = (string) Str::uuid();
    $this->flow->driver->push(function () use ($agent, $requestId) {
        $this->actingAs($this->admin)->postJson("{$this->base}/agentes/{$agent->id}/testar/parar", ['request_id' => $requestId])->assertOk();

        return AgentFlow::out(['mensagens' => ['tarde demais']]);
    });

    $this->actingAs($this->admin)->post("{$this->base}/agentes/{$agent->id}/testar", ['text' => 'oi', 'request_id' => $requestId])
        ->assertOk()->assertJsonPath('stopped', true)->assertJsonCount(1, 'messages')->assertJsonPath('messages.0.text', 'oi');
});

it('a execução mostra os dados lidos de cada arquivo, mascarados para quem não pode ver dados pessoais (D-155)', function () {
    $media = new MediaScenario($this, $this->tenant, $this->key);
    $this->llm->push('midia.classificacao', Fake::classification('documento_identidade', 0.96, 'rg', 'frente'));
    $this->llm->push('midia.extracao', Fake::extraction(['nome' => ['ANA LIMA', 0.95], 'cpf' => ['529.982.247-25', 0.97], 'validade' => [null, 0.0]]));
    [$message, $attachment] = $media->upload(S::jpeg(S::card()), text: 'segue meu documento');
    $media->analyze($attachment);
    $this->travel(5)->seconds();
    $this->flow->driver->push(AgentFlow::out(['mensagens' => ['Recebi!']]));
    $this->asTenant($this->tenant, fn () => app(TurnOrchestrator::class)->run($message['turn_id']));
    $id = $this->asTenant($this->tenant, fn () => Execution::query()->sole()->id);
    $files = fn ($user) => $this->actingAs($user)->get("{$this->base}/execucoes/$id")->assertOk()->viewData('page')['props']['selected']['files'];

    $seen = $files(Panel::user(Role::Admin, ['can_reveal_pii' => true], $this->tenant));
    expect($seen)->toHaveCount(1)->and($seen[0]['status'])->toBe('analyzed')->and($seen[0]['url'])->not->toBeNull();
    $page = $seen[0]['pages'][0];
    $values = array_column($page['fields'], 'value', 'key');
    expect($page['type'])->toBe('Documento de identidade')
        ->and($values['nome'])->toBe('ANA LIMA')
        ->and($values['cpf'])->toBe('529.982.247-25')
        ->and($page['missing'])->toContain('Validade')
        ->and(array_column($page['checks'], 'text'))->toContain('CPF: CPF com dígitos corretos');

    $masked = json_encode($files($this->reader), JSON_UNESCAPED_UNICODE);
    expect($masked)->not->toContain('ANA LIMA')->not->toContain('529.982.247-25');
});
