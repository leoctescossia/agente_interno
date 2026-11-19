<?php

use App\Domain\Conversation\Models\Conversation;
use App\Domain\Flow\FlowImporter;
use App\Domain\Flow\FlowPublisher;
use App\Domain\Flow\Models\FlowDefinition;
use App\Domain\Flow\Models\FlowParameter;
use App\Domain\Flow\Models\FlowVersion;
use App\Domain\Flow\Models\MessageTemplate;
use App\Domain\Flow\ParameterResolver;
use App\Domain\Knowledge\KnowledgeIndexer;
use App\Domain\Knowledge\Models\KnowledgeDocument;
use App\Domain\Knowledge\Models\KnowledgeDocumentVersion;
use App\Domain\Panel\LineDiff;
use App\Domain\Panel\Models\AuditLog;
use App\Domain\Panel\Role;
use App\Filament\Resources\Flows\Pages\ListFlows;
use App\Filament\Resources\Flows\Pages\ViewFlow;
use App\Filament\Resources\Flows\RelationManagers\VersionsRelationManager;
use App\Filament\Resources\Knowledge\Pages\ListKnowledge;
use App\Filament\Resources\Knowledge\Pages\ViewKnowledge;
use App\Filament\Resources\Knowledge\RelationManagers\VersionsRelationManager as KnowledgeVersions;
use App\Filament\Resources\Parameters\Pages\ListParameters;
use App\Filament\Resources\Templates\Pages\ListTemplates;
use App\Jobs\IndexKnowledgeVersionJob;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FlowFixture;
use Tests\Support\Panel;

use function Pest\Livewire\livewire;

beforeEach(function () {
    ['tenant' => $this->tenant, 'client' => $this->client] = $this->makeClient();
    $this->actingAs($this->admin = Panel::user(Role::Admin));
    Panel::enter($this->tenant);
});

function publishFixture(): FlowVersion
{
    return app(FlowPublisher::class)->publish(app(FlowImporter::class)->import(FlowFixture::yaml()));
}

it('importa fluxo pelo editor, recusa YAML inválido com os erros do compilador e audita', function () {
    livewire(ListFlows::class)
        ->callAction('importFlow', ['source_yaml' => "fluxo: x\netapas: []\n"])
        ->assertHasActionErrors(['source_yaml']);
    expect(FlowDefinition::query()->count())->toBe(0);

    livewire(ListFlows::class)
        ->callAction('importFlow', ['source_yaml' => FlowFixture::yaml()])
        ->assertHasNoActionErrors();

    $version = FlowVersion::query()->sole();
    expect($version->status)->toBe(FlowVersion::STATUS_DRAFT)
        ->and(AuditLog::query()->where('action', 'import_flow')->count())->toBe(1);
});

it('publica, mostra diff e faz rollback para a versão anterior', function () {
    $v1 = publishFixture();
    $definition = $v1->definition;
    $v2 = app(FlowImporter::class)->import(str_replace('Olá! Eu sou a Ane, assistente virtual.', 'Oi! Aqui é a Ane.', FlowFixture::yaml()));

    expect(LineDiff::unified($v1->source_yaml, $v2->source_yaml))
        ->toContain('- '.'  saudacao: Olá! Eu sou a Ane, assistente virtual.')
        ->toContain('+ '.'  saudacao: Oi! Aqui é a Ane.');

    $rm = fn () => livewire(VersionsRelationManager::class, ['ownerRecord' => $definition->fresh(), 'pageClass' => ViewFlow::class]);

    $rm()->callAction(TestAction::make('publish')->table($v2), ['reason' => 'novo texto de saudação'])->assertHasNoActionErrors();
    expect($definition->fresh()->published_version_id)->toBe($v2->id)
        ->and($v1->fresh()->status)->toBe(FlowVersion::STATUS_ARCHIVED);

    $rm()->assertTableActionHasLabel('publish', 'Rollback', $v1->fresh())
        ->callAction(TestAction::make('publish')->table($v1->fresh()), ['reason' => 'voltar'])->assertHasNoActionErrors();
    expect($definition->fresh()->published_version_id)->toBe($v1->id)
        ->and(AuditLog::query()->where('action', 'publish_flow')->count())->toBe(2);
});

it('migra conversas entre versões com mapeamento validado', function () {
    $v1 = publishFixture();
    $v2 = app(FlowImporter::class)->import(str_replace('Olá! Eu sou a Ane, assistente virtual.', 'Oi!', FlowFixture::yaml()));
    $conversation = Conversation::create(['conversation_key' => 'conta1:+5584999990001', 'flow_version_id' => $v1->id, 'api_client_id' => $this->client->id]);

    livewire(ViewFlow::class, ['record' => $v1->flow_definition_id])
        ->callAction('migrate', ['from' => $v1->id, 'to' => $v2->id, 'map' => ['nao_existe' => 'coleta_nome'], 'reason' => 'teste'])
        ->assertNotified('Migração não realizada');
    expect($conversation->fresh()->flow_version_id)->toBe($v1->id);

    livewire(ViewFlow::class, ['record' => $v1->flow_definition_id])
        ->callAction('migrate', ['from' => $v1->id, 'to' => $v2->id, 'map' => [], 'reason' => 'nova versão']);
    expect($conversation->fresh()->flow_version_id)->toBe($v2->id)
        ->and(AuditLog::query()->where('action', 'migrate_conversations')->sole()->after['conversas'])->toBe(1);
});

it('operador não vê ações de configuração', function () {
    publishFixture();
    $this->actingAs(Panel::user(Role::Operador, tenant: $this->tenant));

    livewire(ListFlows::class)->assertActionHidden('importFlow');
    livewire(ListParameters::class)->assertActionHidden('define');
    livewire(ListKnowledge::class)->assertActionHidden('newDocument');
});

it('edita template: nova versão ativa, a anterior fica no histórico; recusa variável que o fluxo não fornece', function () {
    publishFixture();
    $template = MessageTemplate::query()->where('key', 'saudacao')->where('active', true)->sole();

    livewire(ListTemplates::class)
        ->assertActionVisible(TestAction::make('newVersion')->table($template))
        ->callAction(TestAction::make('newVersion')->table($template), ['mode' => 'exato', 'body' => 'Oi! Eu sou a Ane.', 'reason' => 'texto mais curto'])
        ->assertHasNoActionErrors()
        ->assertNotified('saudacao v2 ativa.');
    expect(MessageTemplate::query()->where('key', 'saudacao')->orderBy('version')->pluck('active')->all())->toBe([false, true]);

    $current = MessageTemplate::query()->where('key', 'saudacao')->where('active', true)->sole();
    livewire(ListTemplates::class)
        ->callAction(TestAction::make('newVersion')->table($current), ['mode' => 'exato', 'body' => 'Oi {{ cpf_inexistente }}!', 'reason' => 'teste'])
        ->assertNotified('Template não alterado');
    expect(MessageTemplate::query()->where('key', 'saudacao')->where('active', true)->sole()->body)->toBe('Oi! Eu sou a Ane.')
        ->and(AuditLog::query()->where('action', 'edit_template')->count())->toBe(1);
});

it('define parâmetro com o tipo declarado, vale no snapshot e pode voltar ao padrão', function () {
    $version = publishFixture();

    livewire(ListParameters::class)
        ->callAction('define', ['key' => 'retomada.inatividade_s', 'value' => 'muito', 'reason' => 'x'])
        ->assertHasActionErrors(['value']);
    livewire(ListParameters::class)
        ->callAction('define', ['key' => 'chave.inventada', 'value' => '1', 'reason' => 'x'])
        ->assertHasActionErrors(['key']);

    livewire(ListParameters::class)
        ->callAction('define', ['key' => 'retomada.inatividade_s', 'value' => '3600', 'reason' => 'retomar antes'])
        ->assertHasNoActionErrors();
    livewire(ListParameters::class)
        ->callAction('define', ['key' => 'conhecimento.categorias', 'value' => 'faq, playbook:objecoes', 'reason' => 'só essas'])
        ->assertHasNoActionErrors();

    $snapshot = app(ParameterResolver::class)->snapshot($version);
    expect($snapshot->get('retomada.inatividade_s'))->toBe(3600)
        ->and($snapshot->get('conhecimento.categorias'))->toBe(['faq', 'playbook:objecoes']);

    livewire(ListParameters::class)
        ->callAction(TestAction::make('delete')->table(FlowParameter::query()->where('key', 'retomada.inatividade_s')->sole()), ['reason' => 'voltar']);
    expect(app(ParameterResolver::class)->snapshot($version)->get('retomada.inatividade_s'))->toBe(86400)
        ->and(AuditLog::query()->pluck('action')->all())->toBe(['edit_parameter', 'edit_parameter', 'delete_parameter']);
});

it('cadastra documento, indexa, aprova e aposenta pelo painel', function () {
    livewire(ListKnowledge::class)
        ->callAction('newDocument', ['title' => 'FAQ', 'category' => 'faq', 'content' => "# Pagamento\n\nBoleto ou Pix."])
        ->assertHasNoActionErrors();
    Queue::assertPushed(IndexKnowledgeVersionJob::class);

    $version = KnowledgeDocumentVersion::query()->sole();
    app(KnowledgeIndexer::class)->index($version);
    $document = KnowledgeDocument::query()->sole();
    $rm = fn () => livewire(KnowledgeVersions::class, ['ownerRecord' => $document, 'pageClass' => ViewKnowledge::class]);

    $rm()->callAction(TestAction::make('approve')->table($version->fresh()));
    expect($version->fresh()->status)->toBe(KnowledgeDocumentVersion::APPROVED)
        ->and($version->fresh()->approved_by)->toBe('painel:'.$this->admin->email);

    $rm()->callAction(TestAction::make('retire')->table($version->fresh()));
    expect($version->fresh()->status)->toBe(KnowledgeDocumentVersion::RETIRED)
        ->and(AuditLog::query()->where('action', 'knowledge')->count())->toBe(3);
});
