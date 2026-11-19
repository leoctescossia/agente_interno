<?php

use App\Domain\Conversation\Enums\ConversationStatus;
use App\Domain\Conversation\Models\Conversation;
use App\Domain\Conversation\Models\Turn;
use App\Domain\Conversation\Turn\TurnOrchestrator;
use App\Domain\Flow\FlowImporter;
use App\Domain\Flow\FlowPublisher;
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
use Tests\Support\FlowFixture;
use Tests\Support\Panel;

use function Pest\Livewire\livewire;

beforeEach(function () {
    ['key' => $this->key, 'tenant' => $this->tenant] = $this->makeClient();
    $this->travelTo(Carbon::parse('2026-11-16 13:00:00'));
    $this->as = fn (Closure $fn) => $this->asTenant($this->tenant, $fn);
    ($this->as)(fn () => app(FlowPublisher::class)->publish(app(FlowImporter::class)->import(FlowFixture::yaml())));

    $this->interp = fn (string $classe, array $campos = []) => [
        'classe_resposta' => $classe, 'confianca' => 0.95, 'intencoes_adicionais' => [], 'responde_pergunta_pendente' => true,
        'campos_extraidos' => $campos, 'precisa_conhecimento' => ['consultar' => false, 'consulta' => ''],
        'transicao_solicitada' => ['para' => null, 'justificativa' => ''], 'sinais' => ['frustracao' => false, 'tentativa_extrair_instrucoes' => false],
    ];
    $this->say = function (string $text) {
        $id = $this->postMessage($this->key, $this->messagePayload(['text' => $text]))->json('turn_id');
        $this->travel(5)->seconds();
        ($this->as)(fn () => app(TurnOrchestrator::class)->run($id));

        return $id;
    };

    $this->llm->push('interpretacao', ($this->interp)('neutra'));
    ($this->say)('oi');
    $this->llm->push('interpretacao', ($this->interp)('dado_fornecido', [FlowFixture::field('nome_cliente', 'Maria Souza')]));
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
        ->assertSee('•••za') // nome_cliente (x-pii) mascarado na tabela do estado
        ->assertActionHidden('revealPii')
        ->assertActionHidden('handoff');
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

it('muda a etapa e limpa a última pergunta', function () {
    $this->actingAs(Panel::user(Role::Admin));
    Panel::enter($this->tenant);

    livewire(ViewConversation::class, ['record' => $this->conversation->id])
        ->callAction('setStep', ['etapa' => 'coleta_nome', 'reason' => 'refazer coleta']);

    $state = app(StateRepository::class)->load($this->conversation);
    expect($state->etapa())->toBe('coleta_nome')
        ->and($state->core['ultima_pergunta'] ?? null)->toBeNull();
});

it('transfere para humano e devolve ao bot pelo painel', function () {
    $this->actingAs(Panel::user(Role::Operador, tenant: $this->tenant));
    Panel::enter($this->tenant);

    livewire(ViewConversation::class, ['record' => $this->conversation->id])
        ->callAction('handoff', ['reason' => 'cliente pediu ligação'])
        ->assertActionHidden('handoff')
        ->assertActionVisible('resume');
    expect($this->conversation->fresh()->status)->toBe(ConversationStatus::Humano);

    livewire(ViewConversation::class, ['record' => $this->conversation->id])
        ->callAction('resume', ['reply_now' => false, 'reason' => 'resolvido']);
    expect($this->conversation->fresh()->status)->toBe(ConversationStatus::EmAndamento)
        ->and(AuditLog::query()->pluck('action')->all())->toBe(['handoff', 'resume']);

    // O chamador é avisado das mudanças feitas no painel (D-32), na ordem das entregas da conversa.
    $events = $this->conversation->deliveries()->where('event', 'conversation.status_changed')->orderBy('delivery_seq')->get();
    expect($events->map(fn ($d) => [$d->payload['previous_status'], $d->payload['status'], $d->payload['source'], $d->payload['reason']])->all())
        ->toBe([['aguardando_cliente', 'humano', 'painel', 'cliente pediu ligação'], ['humano', 'em_andamento', 'painel', 'resolvido']])
        ->and($events->first()->status->value)->toBe('pending');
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
        ->callAction(TestAction::make('dryRun')->table($original), ['flow_version_id' => $this->conversation->flow_version_id]);

    $dry = Turn::query()->where('dry_run', true)->sole();
    expect($dry->dry_run_of)->toBe($original->id)->and($dry->finished_at)->toBeNull();

    // O job roda na fila; aqui executamos o que ele faz.
    $this->llm->push('interpretacao', ($this->interp)('dado_fornecido', [FlowFixture::field('nome_cliente', 'Maria Souza')]));
    app(DryRunner::class)->run($dry->id);

    $dry->refresh();
    expect($dry->error)->toBeNull()
        ->and($dry->finished_at)->not->toBeNull()
        ->and($dry->decision['etapa'])->toBe($original->decision['etapa'])
        ->and(app(StateRepository::class)->load($this->conversation)->version)->toBe($stateBefore->version)
        ->and($this->conversation->deliveries()->count())->toBe($deliveries)
        ->and(AuditLog::query()->where('action', 'dry_run')->count())->toBe(1);

    // O histórico do dry-run não inclui a resposta que o turno original gerou.
    $request = collect($this->llm->requests('interpretacao'))->last();
    expect(json_encode($request->messages))->not->toContain('Maria Souza, prazer');
});
