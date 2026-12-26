<?php

use App\Domain\Ai\Agents\Models\Agent;
use App\Domain\Ai\Assistant\Models\AssistantMessage;
use App\Domain\Ai\Assistant\Models\AssistantThread;
use App\Domain\Ai\Assistant\PanelAssistant;
use App\Domain\Ai\Chat\ChatMessage;
use App\Domain\Ai\Chat\ToolCall;
use App\Domain\Ai\Workflows\Models\Workflow;
use App\Domain\Ai\Workflows\WorkflowService;
use App\Domain\Llm\LlmException;
use App\Domain\Panel\Role;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\AssistantRunJob;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\AgentFlow;
use Tests\Support\FakeChatDriver;
use Tests\Support\Panel;

beforeEach(function () {
    $this->withoutVite();
    config(['ane.panel.require_mfa' => false]);
    ['tenant' => $this->tenant] = $this->makeClient();
    $this->flow = $this->asTenant($this->tenant, fn () => AgentFlow::make(agents: ['clara' => ['name' => 'Clara']]));
    app(TenantContext::class)->set($this->tenant);
    $this->admin = Panel::user(Role::Admin, [], $this->tenant);
    $this->base = '/painel/'.$this->tenant->slug.'/assistente';
    // Roda os jobs do assistente enfileirados.
    $this->work = function () {
        foreach (Queue::pushed(AssistantRunJob::class) as $job) {
            app()->call([$job, 'handle']);
        }
        Queue::fake();
        app(TenantContext::class)->set($this->tenant);
    };
});

it('edita o rascunho de um agente, pede confirmação e só publica quando a pessoa confirma', function () {
    $clara = $this->flow->agents['clara'];
    $published = $clara->published_version_id;
    $this->flow->driver
        ->push(FakeChatDriver::text('Vou ver a Clara.', toolCalls: [new ToolCall('c1', 'ver_agente', ['agente' => 'clara'])]))
        ->push(FakeChatDriver::text('', toolCalls: [new ToolCall('c2', 'editar_agente', ['agente' => 'clara', 'nome' => null, 'papel' => null, 'instrucoes' => null,
            'prompt' => 'Você é a Clara. Sempre confirme o nome do cliente.', 'modelo_id' => null, 'contingencia_id' => null, 'esforco' => null, 'ferramentas' => null])]))
        ->push(FakeChatDriver::text('', toolCalls: [new ToolCall('c3', 'pedir_confirmacao', ['acao' => 'publicar_agente', 'alvo' => 'clara', 'resumo' => 'Clara passa a confirmar o nome.'])]))
        ->push(FakeChatDriver::text('Pronto: mudei o prompt da Clara no rascunho. Falta você confirmar a publicação.'));

    $this->actingAs($this->admin);
    $thread = $this->postJson($this->base, ['text' => 'A Clara deve confirmar o nome do cliente', 'model_id' => $this->flow->model->id])
        ->assertOk()->assertJsonPath('status', 'trabalhando')->json('id');
    $this->postJson($this->base, ['thread_id' => $thread, 'text' => 'outra'])->assertStatus(422); // ainda trabalhando
    ($this->work)();

    $state = $this->getJson("{$this->base}/{$thread}/estado")->assertOk()->assertJsonPath('status', 'livre')->json();
    $roles = array_column($state['messages'], 'role');
    expect($roles)->toBe(['user', 'assistant', 'tool', 'assistant', 'tool', 'assistant', 'evento', 'tool', 'assistant']);
    $clara->refresh();
    expect($clara->prompt)->toBe('Você é a Clara. Sempre confirme o nome do cliente.')
        ->and($clara->prompt_mode)->toBe(Agent::MODE_MANUAL)
        ->and($clara->published_version_id)->toBe($published);

    // O modelo recebe o resultado das ferramentas e as ferramentas do assistente.
    $requests = $this->flow->driver->requests;
    expect(collect($requests[0]['request']->tools)->pluck('name')->all())->toContain('salvar_fluxo')->toContain('pedir_confirmacao')
        ->and(json_decode(collect($requests[1]['request']->messages)->last()->text, true)['chave'])->toBe('clara');

    $action = AssistantMessage::query()->where('role', 'evento')->sole();
    $this->postJson("{$this->base}/acoes/{$action->id}/confirmar")->assertOk();
    expect($action->fresh()->action['status'])->toBe('feita')
        ->and($clara->fresh()->published_version_id)->not->toBe($published)
        ->and($clara->fresh()->publishedVersion->prompt)->toContain('confirme o nome');
    $this->postJson("{$this->base}/acoes/{$action->id}/confirmar")->assertStatus(422);

    // Na próxima mensagem, o modelo fica sabendo da confirmação.
    $this->flow->driver->push(FakeChatDriver::text('Publicado.'));
    $this->postJson($this->base, ['thread_id' => $thread, 'text' => 'valeu'])->assertOk();
    ($this->work)();
    $last = collect($this->flow->driver->requests)->last()['request']->messages;
    expect(collect($last)->pluck('text')->implode(' | '))->toContain('(evento do sistema) Publicar Clara: feita');
});

it('salva um fluxo novo no rascunho e ativa só com confirmação', function () {
    $graph = $this->flow->workflow->graph;
    $this->flow->driver
        ->push(FakeChatDriver::text('', toolCalls: [new ToolCall('c1', 'salvar_fluxo', ['fluxo_id' => null, 'nome' => 'Pós-venda', 'grafo' => json_encode($graph)])]))
        ->push(function ($request) {
            $saved = json_decode(collect($request->messages)->last()->text, true);

            return FakeChatDriver::text('', toolCalls: [new ToolCall('c2', 'pedir_confirmacao', ['acao' => 'ativar_fluxo', 'alvo' => $saved['fluxo_id'], 'resumo' => 'Troca o fluxo ativo.'])]);
        })
        ->push(FakeChatDriver::text('Fluxo pronto; confirme para ativar.'));

    $this->actingAs($this->admin);
    $this->postJson($this->base, ['text' => 'monte um fluxo de pós-venda', 'model_id' => $this->flow->model->id])->assertOk();
    ($this->work)();

    $new = Workflow::query()->where('name', 'Pós-venda')->sole();
    expect($new->active)->toBeFalse()->and($new->published_version_id)->toBeNull();
    $action = AssistantMessage::query()->where('role', 'evento')->sole();
    $messages = $this->postJson("{$this->base}/acoes/{$action->id}/confirmar")->assertOk()->json('messages');
    expect(collect($messages)->firstWhere('role', 'evento')['action'])->toMatchArray(['status' => 'feita', 'rotulo' => 'Publicar e ativar Pós-venda']);
    expect($new->fresh()->active)->toBeTrue()->and($this->flow->workflow->fresh()->active)->toBeFalse();
});

it('erros: ferramenta com dado inválido volta para o modelo, falha do modelo marca a conversa e só admin usa', function () {
    $this->flow->driver
        ->push(FakeChatDriver::text('', toolCalls: [new ToolCall('c1', 'editar_agente', ['agente' => 'ninguem', 'prompt' => 'x'])]))
        ->push(new LlmException('limite do plano atingido', retryable: false));

    $this->actingAs($this->admin);
    $thread = $this->postJson($this->base, ['text' => 'mude o prompt', 'model_id' => $this->flow->model->id])->json('id');
    ($this->work)();
    $this->asTenant($this->tenant, function () use ($thread) {
        expect(AssistantMessage::query()->where('role', 'tool')->sole()->is_error)->toBeTrue()
            ->and(AssistantThread::query()->find($thread)->status)->toBe('falhou')
            ->and(AssistantThread::query()->find($thread)->error)->toContain('limite do plano');
    });

    $this->get($this->base)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Assistant/Index')->has('threads', 1)->has('models', 1));
    $this->get("{$this->base}/{$thread}")->assertOk()->assertInertia(fn (Assert $page) => $page->where('selected.id', $thread));

    $operator = Panel::user(Role::Operador, [], $this->tenant);
    $this->actingAs($operator)->get($this->base)->assertForbidden();
    $this->actingAs($operator)->postJson($this->base, ['text' => 'oi'])->assertForbidden();
    // Conversas são de cada pessoa.
    $other = Panel::user(Role::Admin, [], $this->tenant);
    $this->actingAs($other)->getJson("{$this->base}/{$thread}/estado")->assertNotFound();
});

it('ver_fluxo e confirmar funcionam com vários fluxos publicados (sem carregar relação sob demanda)', function () {
    // Segundo fluxo publicado: com mais de um modelo carregado, o Laravel recusa relação carregada sob demanda.
    $service = app(WorkflowService::class);
    $other = $service->create('Outro', 'teste');
    $service->saveDraft($other, $this->flow->workflow->graph);
    $service->publish($other, 'teste', 'v1');
    $this->flow->driver
        ->push(FakeChatDriver::text('', toolCalls: [new ToolCall('c1', 'ver_fluxo', ['fluxo_id' => $other->id])]))
        ->push(FakeChatDriver::text('', toolCalls: [new ToolCall('c2', 'pedir_confirmacao', ['acao' => 'ativar_fluxo', 'alvo' => $other->id, 'resumo' => 'Ativa o outro.'])]))
        ->push(FakeChatDriver::text('Confirme para ativar.'));

    $this->actingAs($this->admin);
    $this->postJson($this->base, ['text' => 'ative o outro fluxo', 'model_id' => $this->flow->model->id])->assertOk();
    ($this->work)();

    $seen = json_decode((string) AssistantMessage::query()->where('tool_name', 'ver_fluxo')->sole()->text, true);
    expect($seen['fluxo']['id'])->toBe($other->id)->and($seen['fluxo']['rascunho_difere_do_publicado'])->toBeFalse();
    $action = AssistantMessage::query()->where('role', 'evento')->sole();
    $this->postJson("{$this->base}/acoes/{$action->id}/confirmar")->assertOk();
    expect($other->fresh()->active)->toBeTrue();
});

it('resultados e argumentos antigos de ferramentas vão encurtados; os recentes, inteiros', function () {
    $big = str_repeat('a', 10_000);
    $messages = [
        ChatMessage::user('veja a Clara'),
        ChatMessage::assistant('', [new ToolCall('c1', 'ver_agente', ['agente' => 'clara'])]),
        ChatMessage::toolResult('c1', $big),
        ChatMessage::assistant('', [new ToolCall('c2', 'editar_agente', ['agente' => 'clara', 'prompt' => $big])]),
        ChatMessage::toolResult('c2', '{"salvo":true}'),
        ChatMessage::assistant('Feito.'),
        ChatMessage::user('ok'),
        ChatMessage::assistant('Certo.'),
        ChatMessage::user('agora a Gabi'),
        ChatMessage::assistant('', [new ToolCall('c3', 'ver_agente', ['agente' => 'gabi'])]),
        ChatMessage::toolResult('c3', $big),
    ];
    $out = PanelAssistant::compact($messages);

    expect(mb_strlen($out[2]->text))->toBeLessThan(2700)->and($out[2]->text)->toContain('chame a ferramenta de novo')
        ->and($out[3]->toolCalls[0]->arguments['agente'])->toBe('clara')
        ->and(mb_strlen($out[3]->toolCalls[0]->arguments['prompt']))->toBeLessThan(700)
        ->and($out[3]->toolCalls[0]->id)->toBe('c2')
        ->and($out[10]->text)->toBe($big) // recente: inteiro
        ->and(count($out))->toBe(count($messages));
});

it('parar: encerra a execução, não roda a próxima ferramenta e deixa seguir a conversa', function () {
    $this->actingAs($this->admin);
    $thread = null;
    $edit = fn (string $id, string $prompt) => new ToolCall($id, 'editar_agente', ['agente' => 'clara', 'prompt' => $prompt]);
    $this->flow->driver
        ->push(FakeChatDriver::text('', toolCalls: [$edit('c1', 'Primeira mudança.')]))
        ->push(function () use (&$thread, $edit) {
            // A pessoa para enquanto o modelo responde.
            $this->postJson("{$this->base}/{$thread}/parar")->assertOk()->assertJsonPath('status', 'livre');

            return FakeChatDriver::text('', toolCalls: [$edit('c2', 'Não pode ser salva.')]);
        });
    $thread = $this->postJson($this->base, ['text' => 'mude todos', 'model_id' => $this->flow->model->id])->json('id');
    ($this->work)();

    expect($this->flow->agents['clara']->fresh()->prompt)->toBe('Primeira mudança.');
    $state = $this->getJson("{$this->base}/{$thread}/estado")->assertJsonPath('status', 'livre')->assertJsonPath('error', null)->json();
    expect(array_column($state['messages'], 'role'))->toBe(['user', 'assistant', 'tool', 'assistant'])
        ->and(end($state['messages'])['text'])->toContain('Parei aqui');
    $this->postJson("{$this->base}/{$thread}/parar")->assertOk(); // de novo: não faz nada
    expect(AssistantMessage::query()->count())->toBe(4);

    $this->flow->driver->push(FakeChatDriver::text('Continuando.'));
    $this->postJson($this->base, ['thread_id' => $thread, 'text' => 'continue'])->assertOk();
    ($this->work)();
    $this->getJson("{$this->base}/{$thread}/estado")->assertJsonPath('status', 'livre')->assertJsonCount(6, 'messages');

    $this->actingAs(Panel::user(Role::Admin, [], $this->tenant))->postJson("{$this->base}/{$thread}/parar")->assertNotFound();
});

it('parar na fila: a execução antiga não roda, nem depois de um novo pedido', function () {
    $this->actingAs($this->admin);
    $thread = $this->postJson($this->base, ['text' => 'antigo', 'model_id' => $this->flow->model->id])->json('id');
    $this->postJson("{$this->base}/{$thread}/parar")->assertOk();
    $this->travel(1)->seconds();
    $this->postJson($this->base, ['thread_id' => $thread, 'text' => 'novo'])->assertOk();
    $this->flow->driver->push(FakeChatDriver::text('Resposta ao novo.'));
    ($this->work)(); // roda os dois jobs

    expect($this->flow->driver->requests)->toHaveCount(1)
        ->and(AssistantMessage::query()->where('text', 'Resposta ao novo.')->count())->toBe(1);
});

it('chamada de ferramenta sem resultado (execução parada no meio) vai ao modelo com um resultado', function () {
    $this->actingAs($this->admin);
    $thread = AssistantThread::create(['user_id' => $this->admin->id, 'title' => 't', 'provider_model_id' => $this->flow->model->id]);
    AssistantMessage::create(['thread_id' => $thread->id, 'role' => 'user', 'text' => 'oi']);
    AssistantMessage::create(['thread_id' => $thread->id, 'role' => 'assistant', 'tool_calls' => [['id' => 'x1', 'name' => 'listar_agentes', 'arguments' => []]]]);
    $this->travel(1)->seconds();
    $this->flow->driver->push(FakeChatDriver::text('ok'));
    $this->postJson($this->base, ['thread_id' => $thread->id, 'text' => 'continue'])->assertOk();
    ($this->work)();

    $sent = $this->flow->driver->requests[0]['request']->messages;
    expect(array_map(fn ($m) => $m->role, $sent))->toBe(['user', 'assistant', 'tool', 'user'])->and($sent[2]->text)->toContain('não executada');
});
