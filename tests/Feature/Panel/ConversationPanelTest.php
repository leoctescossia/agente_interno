<?php

use App\Domain\Ai\Runtime\Models\Execution;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Message;
use App\Domain\Conversation\Models\MessageAttachment;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Conversation\Turn\TurnOrchestrator;
use App\Domain\Llm\Models\LlmCall;
use App\Domain\Media\Models\MediaAnalysis;
use App\Domain\Memory\Models\StateEvent;
use App\Domain\Memory\StateRepository;
use App\Domain\Panel\DryRunner;
use App\Domain\Panel\Models\AuditLog;
use App\Domain\Panel\Role;
use App\Jobs\DryRunTurnJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\AgentFlow;
use Tests\Support\Panel;

beforeEach(function () {
    $this->withoutVite();
    config(['ane.panel.require_mfa' => false]);
    ['key' => $this->key, 'tenant' => $this->tenant] = $this->makeClient();
    $this->travelTo(Carbon::parse('2026-11-16 13:00:00'));
    $this->as = fn (Closure $fn) => $this->asTenant($this->tenant, $fn);
    $this->flow = ($this->as)(fn () => AgentFlow::make());
    $this->say = function (string $text) {
        $id = $this->postMessage($this->key, $this->messagePayload(['text' => $text]))->json('turn_id');
        $this->travel(5)->seconds();
        ($this->as)(fn () => app(TurnOrchestrator::class)->run($id));

        return $id;
    };

    $this->flow->driver->push(AgentFlow::out(['mensagens' => ['Oi! Qual é o seu nome?']]));
    ($this->say)('oi');
    $this->flow->driver->push(AgentFlow::out(['etapa' => 'qualificacao', 'mensagens' => ['Maria Souza, prazer!'],
        'dados' => [AgentFlow::field('nome_cliente', 'Maria Souza'), AgentFlow::field('cpf', '529.982.247-25')]]));
    ($this->say)('meu nome é Maria Souza, cpf 529.982.247-25');

    $this->conversation = ($this->as)(fn () => Conversation::query()->sole());
    $this->base = '/painel/'.$this->tenant->slug.'/conversas';
    $this->url = $this->base.'/'.$this->conversation->id;
    $this->state = fn () => ($this->as)(fn () => app(StateRepository::class)->load($this->conversation));
});

it('lista e abre a conversa com dados pessoais mascarados', function () {
    $this->actingAs(Panel::user(Role::Leitura, tenant: $this->tenant));

    $this->get($this->base)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Conversations/Index')
        ->where('conversations.data.0.key', 'conta1:+5584999990000')
        ->where('conversations.data.0.etapa', 'qualificacao'));
    $this->get($this->base.'?etapa=proposta')->assertInertia(fn (Assert $page) => $page->has('conversations.data', 0));

    $response = $this->get($this->url)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Conversations/Show')
        ->where('revealed', false)
        ->where('conversation.etapa', 'qualificacao')
        ->where('conversation.agent', 'recepcao')
        ->where('can', ['reveal' => false, 'operate' => false])
        ->has('turns', 2)
        ->has('executions', 2)
        ->etc());
    $props = json_encode($response->viewData('page')['props'], JSON_UNESCAPED_UNICODE);
    // O CPF some até do texto da mensagem; o nome (pii no fluxo) aparece mascarado no estado.
    expect($props)->not->toContain('529.982.247-25')->toContain('•••za');
});

it('revelar dados pessoais exige permissão e motivo, fica na auditoria e expira', function () {
    $this->actingAs(Panel::user(Role::Leitura, tenant: $this->tenant));
    $this->post($this->url.'/revelar', ['reason' => 'x'])->assertForbidden();

    $this->actingAs(Panel::user(Role::Operador, ['can_reveal_pii' => true], $this->tenant));
    $this->post($this->url.'/revelar', ['reason' => ''])->assertSessionHasErrors('reason');
    $this->post($this->url.'/revelar', ['reason' => 'conferência pedida pelo cliente'])->assertSessionHas('status');

    $props = json_encode($this->get($this->url)->viewData('page')['props']);
    expect($props)->toContain('529.982.247-25')->toContain('Maria Souza');
    $log = AuditLog::query()->sole();
    expect($log->action)->toBe('reveal_pii')
        ->and($log->tenant_id)->toBe($this->tenant->id)
        ->and($log->subject_id)->toBe($this->conversation->id)
        ->and($log->reason)->toBe('conferência pedida pelo cliente');

    $this->travel(16)->minutes();
    expect(json_encode($this->get($this->url)->viewData('page')['props']))->not->toContain('529.982.247-25');
});

it('edita campo do estado com validação, state_events de origem painel e auditoria', function () {
    $user = Panel::user(Role::Operador, tenant: $this->tenant);
    $this->actingAs($user)->post($this->url.'/estado', [
        'action' => 'campo', 'campo' => 'nome_cliente', 'valor' => 'Maria de Souza', 'fonte' => 'confirmado', 'reason' => 'cliente corrigiu por telefone',
    ])->assertSessionHas('status');

    expect(($this->state)()->field('nome_cliente')->valor)->toBe('Maria de Souza');
    $event = ($this->as)(fn () => StateEvent::query()->where('origin', 'painel')->sole());
    expect($event->path)->toBe('dados.nome_cliente')
        ->and($event->actor)->toBe('painel:'.$user->email)
        ->and($event->reason)->toBe('cliente corrigiu por telefone')
        ->and(AuditLog::query()->where('action', 'edit_state')->count())->toBe(1);

    $this->post($this->url.'/estado', ['action' => 'apagar', 'campo' => 'nome_cliente', 'reason' => 'pedido do cliente'])->assertSessionHas('status');
    expect(($this->state)()->field('nome_cliente'))->toBeNull();
});

it('recusa valor inválido e etapa inexistente sem alterar o estado; leitura não edita', function () {
    $this->actingAs(Panel::user(Role::Admin));
    $before = ($this->state)();

    $this->post($this->url.'/estado', ['action' => 'etapa', 'etapa' => 'nao_existe', 'reason' => 'teste'])->assertSessionHas('error');
    $this->post($this->url.'/estado', ['action' => 'campo', 'campo' => 'cpf', 'valor' => '111.111.111-11', 'reason' => 'teste'])->assertSessionHas('error');
    $this->post($this->url.'/estado', ['action' => 'campo', 'campo' => 'cpf', 'valor' => '1'])->assertSessionHasErrors('reason');

    expect(($this->state)()->version)->toBe($before->version)
        ->and(AuditLog::query()->count())->toBe(0);

    $this->actingAs(Panel::user(Role::Leitura, tenant: $this->tenant))
        ->post($this->url.'/estado', ['action' => 'etapa', 'etapa' => 'proposta', 'reason' => 'x'])->assertForbidden();
});

it('muda a etapa pelas etapas do fluxo, com o motivo registrado', function () {
    $this->actingAs(Panel::user(Role::Admin))
        ->post($this->url.'/estado', ['action' => 'etapa', 'etapa' => 'proposta', 'reason' => 'cliente já tem proposta'])->assertSessionHas('status');

    $state = ($this->state)();
    expect($state->etapa())->toBe('proposta')
        ->and($state->core['motivo_etapa'])->toBe('definida no painel: cliente já tem proposta');
});

it('dry-run reexecuta o turno sem tocar no estado nem nas entregas', function () {
    Queue::fake();
    $this->actingAs(Panel::user(Role::Operador, tenant: $this->tenant));
    $original = ($this->as)(fn () => Turn::query()->where('status', 'committed')->orderByDesc('created_at')->first());
    $stateBefore = ($this->state)();
    $deliveries = ($this->as)(fn () => $this->conversation->deliveries()->count());

    $this->post("{$this->url}/turnos/{$original->id}/dry-run", ['workflow_version_id' => $original->workflow_version_id])->assertSessionHas('status');
    Queue::assertPushed(DryRunTurnJob::class);

    $dry = ($this->as)(fn () => Turn::query()->where('dry_run', true)->sole());
    expect($dry->dry_run_of)->toBe($original->id)->and($dry->finished_at)->toBeNull();

    $this->flow->driver->push(AgentFlow::out(['etapa' => 'qualificacao', 'mensagens' => ['Maria Souza, prazer!']]));
    ($this->as)(fn () => app(DryRunner::class)->run($dry->id));

    $dry->refresh();
    expect($dry->error)->toBeNull()
        ->and($dry->finished_at)->not->toBeNull()
        ->and($dry->decision['etapa'])->toBe($original->decision['etapa'])
        ->and(($this->as)(fn () => Execution::query()->where('turn_id', $dry->id)->sole()->dry_run))->toBeTrue()
        ->and(($this->state)()->version)->toBe($stateBefore->version)
        ->and(($this->as)(fn () => $this->conversation->deliveries()->count()))->toBe($deliveries)
        ->and(AuditLog::query()->where('action', 'dry_run')->count())->toBe(1);

    // O histórico do dry-run não inclui a resposta que o turno original gerou.
    expect(collect($this->flow->driver->requests)->last()['request']->messages[0]->text)->not->toContain('Maria Souza, prazer');

    $this->post("{$this->url}/turnos/{$dry->id}/dry-run", ['workflow_version_id' => $original->workflow_version_id])->assertSessionHas('error');
});

it('mostra o custo da conversa e de cada resposta, com supervisão e leitura de arquivos (D-154)', function () {
    [$last, $turnId] = ($this->as)(function () {
        LlmCall::query()->delete();
        $turn = Turn::query()->orderByDesc('created_at')->first();
        $in = Message::query()->where('turn_id', $turn->id)->where('direction', 'in')->sole();
        $attachment = MessageAttachment::query()->forceCreate(['tenant_id' => $this->tenant->id, 'conversation_id' => $this->conversation->id, 'message_id' => $in->id,
            'external_id' => 'a1', 'kind' => 'image', 'status' => 'analyzed']);
        $analysis = MediaAnalysis::query()->forceCreate(['tenant_id' => $this->tenant->id, 'conversation_id' => $this->conversation->id, 'attachment_id' => $attachment->id,
            'page' => 1, 'pipeline_version' => '4', 'status' => 'analyzed']);
        $call = fn (string $slot, ?int $cost, array $extra) => LlmCall::query()->create(['conversation_id' => $this->conversation->id, 'slot' => $slot, 'purpose' => $slot,
            'model' => 'm', 'latency_ms' => 1, 'status' => 'ok', 'cost_micros' => $cost, ...$extra]);
        $call('agente', 3000, ['turn_id' => $turn->id]);
        $call('supervisao', 9000, ['turn_id' => $turn->id]);
        $call('media', 2500, ['media_analysis_id' => $analysis->id]);
        $call('media', null, ['media_analysis_id' => $analysis->id]);
        $call('agente', 1000, ['turn_id' => Turn::query()->orderBy('created_at')->first()->id]);

        return [Message::query()->where('turn_id', $turn->id)->where('direction', 'out')->orderByDesc('part')->first()->id, $turn->id];
    });
    $this->actingAs(Panel::user(Role::Leitura, tenant: $this->tenant));

    $this->get($this->base)->assertInertia(fn (Assert $page) => $page->where('conversations.data.0.costMicros', 15500));
    $costs = $this->get($this->url)->assertOk()->viewData('page')['props']['costs'];
    expect($costs)->toMatchArray(['total' => 15500, 'agente' => 4000, 'supervisao' => 9000, 'arquivos' => 2500, 'semPreco' => 1])
        ->and($costs['byMessage'])->toHaveCount(2)
        ->and($costs['byMessage'][$last])->toMatchArray(['total' => 14500, 'agente' => 3000, 'supervisao' => 9000, 'arquivos' => 2500, 'semPreco' => 1]);
});
