<?php

use App\Domain\Ai\Runtime\Models\Execution;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Conversation\Turn\TurnOrchestrator;
use App\Domain\Memory\Models\StateEvent;
use App\Domain\Memory\StateRepository;
use App\Domain\Panel\DryRunner;
use App\Domain\Panel\Models\AuditLog;
use App\Domain\Panel\Role;
use App\Filament\Resources\Conversations\Pages\ListConversations;
use App\Filament\Resources\Conversations\Pages\ViewConversation;
use App\Filament\Resources\Conversations\RelationManagers\TurnsRelationManager;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Carbon;
use Tests\Support\AgentFlow;
use Tests\Support\Panel;

use function Pest\Livewire\livewire;

beforeEach(function () {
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
});

it('lista e abre a conversa com dados pessoais mascarados', function () {
    $this->actingAs(Panel::user(Role::Leitura, tenant: $this->tenant));
    Panel::enter($this->tenant);

    livewire(ListConversations::class)->assertCanSeeTableRecords([$this->conversation]);

    livewire(ViewConversation::class, ['record' => $this->conversation->id])
        ->assertOk()
        ->assertSee('conta1:+5584999990000')
        ->assertDontSee('529.982.247-25')
        ->assertSee('•••za') // nome_cliente (pii no fluxo) mascarado na tabela do estado
        ->assertActionHidden('revealPii');
});

it('revelar dados pessoais exige permissão e motivo, e fica na auditoria', function () {
    $this->actingAs(Panel::user(Role::Operador, ['can_reveal_pii' => true], $this->tenant));
    Panel::enter($this->tenant);

    livewire(ViewConversation::class, ['record' => $this->conversation->id])
        ->assertDontSee('529.982.247-25')
        ->callAction('revealPii', ['reason' => ''])
        ->assertHasActionErrors(['reason' => 'required'])
        ->fillForm(['reason' => 'conferência pedida pelo cliente'])
        ->callMountedAction()
        ->assertSee('529.982.247-25')
        ->assertSee('Maria Souza');

    $log = AuditLog::query()->sole();
    expect($log->action)->toBe('reveal_pii')
        ->and($log->tenant_id)->toBe($this->tenant->id)
        ->and($log->subject_id)->toBe($this->conversation->id)
        ->and($log->reason)->toBe('conferência pedida pelo cliente');
});

it('edita campo do estado com validação do schema, state_events de origem painel e auditoria', function () {
    $user = Panel::user(Role::Operador, tenant: $this->tenant);
    $this->actingAs($user);
    Panel::enter($this->tenant);

    livewire(ViewConversation::class, ['record' => $this->conversation->id])
        ->assertActionVisible('editField')
        ->callAction('editField', ['campo' => 'nome_cliente', 'valor' => 'Maria de Souza', 'fonte' => 'confirmado', 'reason' => 'cliente corrigiu por telefone'])
        ->assertHasNoActionErrors()
        ->assertNotified('Estado atualizado (registrado na auditoria).');

    $state = app(StateRepository::class)->load($this->conversation);
    expect($state->field('nome_cliente')->valor)->toBe('Maria de Souza');

    $event = StateEvent::query()->where('origin', 'painel')->sole();
    expect($event->path)->toBe('dados.nome_cliente')
        ->and($event->actor)->toBe('painel:'.$user->email)
        ->and($event->reason)->toBe('cliente corrigiu por telefone')
        ->and(AuditLog::query()->where('action', 'edit_state')->count())->toBe(1);
});

it('recusa valor inválido e etapa inexistente sem alterar o estado', function () {
    $this->actingAs(Panel::user(Role::Admin));
    Panel::enter($this->tenant);
    $before = app(StateRepository::class)->load($this->conversation);

    // O formulário só oferece etapas e campos do fluxo; valor fora do schema é recusado pelo StateEditor.
    livewire(ViewConversation::class, ['record' => $this->conversation->id])
        ->callAction('setStep', ['etapa' => 'nao_existe', 'reason' => 'teste'])
        ->assertHasActionErrors(['etapa']);
    livewire(ViewConversation::class, ['record' => $this->conversation->id])
        ->callAction('editField', ['campo' => 'cpf', 'valor' => '111.111.111-11', 'fonte' => 'confirmado', 'reason' => 'teste'])
        ->assertHasNoActionErrors()
        ->assertNotified('Estado não alterado');

    expect(app(StateRepository::class)->load($this->conversation)->version)->toBe($before->version)
        ->and(AuditLog::query()->count())->toBe(0);
});

it('muda a etapa pelas etapas do fluxo, com o motivo registrado', function () {
    $this->actingAs(Panel::user(Role::Admin));
    Panel::enter($this->tenant);

    livewire(ViewConversation::class, ['record' => $this->conversation->id])
        ->callAction('setStep', ['etapa' => 'proposta', 'reason' => 'cliente já tem proposta']);

    $state = app(StateRepository::class)->load($this->conversation);
    expect($state->etapa())->toBe('proposta')
        ->and($state->core['motivo_etapa'])->toBe('definida no painel: cliente já tem proposta');
});

it('leitura não edita estado', function () {
    $this->actingAs(Panel::user(Role::Leitura, tenant: $this->tenant));
    Panel::enter($this->tenant);

    livewire(ViewConversation::class, ['record' => $this->conversation->id])
        ->assertActionHidden('editField')
        ->assertActionHidden('setStep');
});

it('dry-run reexecuta o turno sem tocar no estado nem nas entregas', function () {
    $this->actingAs($user = Panel::user(Role::Operador, tenant: $this->tenant));
    Panel::enter($this->tenant);
    $original = Turn::query()->where('status', 'committed')->orderByDesc('created_at')->first();
    $stateBefore = app(StateRepository::class)->load($this->conversation);
    $deliveries = $this->conversation->deliveries()->count();

    livewire(TurnsRelationManager::class, ['ownerRecord' => $this->conversation, 'pageClass' => ViewConversation::class])
        ->callAction(TestAction::make('dryRun')->table($original), ['workflow_version_id' => $original->workflow_version_id]);

    $dry = Turn::query()->where('dry_run', true)->sole();
    expect($dry->dry_run_of)->toBe($original->id)->and($dry->finished_at)->toBeNull();

    // O job roda na fila; aqui executamos o que ele faz.
    $this->flow->driver->push(AgentFlow::out(['etapa' => 'qualificacao', 'mensagens' => ['Maria Souza, prazer!']]));
    ($this->as)(fn () => app(DryRunner::class)->run($dry->id));

    $dry->refresh();
    expect($dry->error)->toBeNull()
        ->and($dry->finished_at)->not->toBeNull()
        ->and($dry->decision['etapa'])->toBe($original->decision['etapa'])
        ->and(Execution::query()->where('turn_id', $dry->id)->sole()->dry_run)->toBeTrue()
        ->and(app(StateRepository::class)->load($this->conversation)->version)->toBe($stateBefore->version)
        ->and($this->conversation->deliveries()->count())->toBe($deliveries)
        ->and(AuditLog::query()->where('action', 'dry_run')->count())->toBe(1);

    // O histórico do dry-run não inclui a resposta que o turno original gerou.
    $request = collect($this->flow->driver->requests)->last()['request'];
    expect($request->messages[0]->text)->not->toContain('Maria Souza, prazer');
});
