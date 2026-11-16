<?php

use App\Domain\Conversation\Models\Conversation;
use App\Domain\Flow\Exceptions\FlowCompilationFailed;
use App\Domain\Flow\FlowImporter;
use App\Domain\Flow\FlowMigrator;
use App\Domain\Flow\FlowPublisher;
use App\Domain\Flow\FlowRepository;
use App\Domain\Flow\Models\FlowDefinition;
use App\Domain\Flow\Models\FlowParameter;
use App\Domain\Flow\Models\FlowVersion;
use App\Domain\Flow\Models\MessageTemplate;
use App\Domain\Flow\ParameterResolver;
use App\Domain\Memory\ConversationState;
use App\Domain\Memory\Models\StateEvent;
use App\Domain\Memory\StateChange;
use App\Domain\Memory\StateRepository;
use Tests\Support\FlowFixture as F;

beforeEach(function () {
    ['tenant' => $this->tenant, 'key' => $this->key] = $this->makeClient();
    $this->as = fn (Closure $fn) => $this->asTenant($this->tenant, $fn);
    $this->import = fn (?string $yaml = null) => ($this->as)(fn () => app(FlowImporter::class)->import($yaml ?? F::yaml(), 'teste'));
    $this->publish = fn (FlowVersion $v) => ($this->as)(fn () => app(FlowPublisher::class)->publish($v, 'teste'));
    $this->v2Yaml = str_replace('Olá! Eu sou a Ane, assistente virtual.', 'Oi! Aqui é a Ane.', F::yaml());
});

it('importa como rascunho, grava os templates e é idempotente para o mesmo arquivo', function () {
    $v1 = ($this->import)();
    $again = ($this->import)();

    expect($v1->status)->toBe('draft')->and($v1->number)->toBe(1)
        ->and($again->id)->toBe($v1->id)
        ->and($v1->label())->toBe('fixture_neutro@1');
    ($this->as)(fn () => expect(MessageTemplate::query()->where('active', true)->count())->toBe(17));

    $v2 = ($this->import)($this->v2Yaml);
    expect($v2->number)->toBe(2);
    ($this->as)(function () {
        $saudacoes = MessageTemplate::query()->where('key', 'saudacao')->orderBy('version')->get();
        expect($saudacoes->pluck('version')->all())->toBe([1, 2])
            ->and($saudacoes->pluck('active')->all())->toBe([false, true]);
    });
});

it('recusa importar fluxo inválido com a lista de erros', function () {
    expect(fn () => ($this->import)("schema_version: 1\nfluxo: x\netapa_inicial: a\netapas: []"))
        ->toThrow(FlowCompilationFailed::class);
});

it('conversas novas usam a versão publicada; as em andamento ficam na versão em que começaram; rollback volta', function () {
    $v1 = ($this->publish)(($this->import)());
    $repo = app(FlowRepository::class);

    $old = ($this->as)(fn () => Conversation::create(['conversation_key' => 'c:1', 'flow_version_id' => $v1->id]));
    $v2 = ($this->publish)(($this->import)($this->v2Yaml));

    ($this->as)(function () use ($repo, $old, $v1, $v2) {
        expect($repo->versionFor($old, $this->tenant)->id)->toBe($v1->id)
            ->and($repo->versionFor(Conversation::create(['conversation_key' => 'c:2']), $this->tenant)->id)->toBe($v2->id)
            ->and(FlowVersion::query()->find($v1->id)->status)->toBe('archived');
    });

    ($this->publish)(($this->as)(fn () => FlowVersion::query()->find($v1->id)));
    ($this->as)(fn () => expect($repo->versionFor(Conversation::create(['conversation_key' => 'c:3']), $this->tenant)->id)->toBe($v1->id));
});

it('não publica se um template referenciado deixou de existir', function () {
    $yamlSemTemplates = preg_replace('/^templates:.*?(?=^etapas:)/ms', '', F::yaml());
    ($this->import)(); // cadastra os templates no banco
    $v2 = ($this->import)($yamlSemTemplates);

    ($this->as)(fn () => MessageTemplate::query()->where('key', 'pedir_nome')->update(['active' => false]));

    expect(fn () => ($this->publish)($v2))->toThrow(FlowCompilationFailed::class, 'pedir_nome');
});

it('migra conversas em andamento com mapeamento de etapas validado e auditado', function () {
    $v1 = ($this->publish)(($this->import)());
    $v2 = ($this->publish)(($this->import)(str_replace(['id: coleta_nome', 'para: coleta_nome'], ['id: identificacao', 'para: identificacao'], F::yaml())));

    $conversation = ($this->as)(function () use ($v1) {
        $c = Conversation::create(['conversation_key' => 'c:1', 'flow_version_id' => $v1->id]);
        app(StateRepository::class)->apply($c, new StateChange(new ConversationState(['etapa' => 'coleta_nome']), [], 0, $v1->id), null);

        return $c;
    });
    $migrator = app(FlowMigrator::class);

    expect(fn () => ($this->as)(fn () => $migrator->plan($v1, $v2, [])))->toThrow(InvalidArgumentException::class, 'coleta_nome');

    $count = ($this->as)(fn () => $migrator->migrate($v1, $v2, ['coleta_nome' => 'identificacao'], 'ana'));

    expect($count)->toBe(1);
    ($this->as)(function () use ($conversation, $v2) {
        $state = app(StateRepository::class)->load($conversation->fresh());
        expect($state->etapa())->toBe('identificacao')
            ->and($state->flowVersionId)->toBe($v2->id)
            ->and($conversation->fresh()->flow_version_id)->toBe($v2->id)
            ->and(StateEvent::query()->where('origin', 'migracao')->where('path', 'core.etapa')->sole()->actor)->toBe('ana');
    });
});

it('resolve parâmetros: núcleo < padrão do fluxo < tenant < fluxo do tenant', function () {
    $v1 = ($this->import)();

    $snapshot = fn () => ($this->as)(fn () => app(ParameterResolver::class)->snapshot($v1));
    expect($snapshot()->get('interpretacao.confianca_minima'))->toBe(0.7)
        ->and($snapshot()->get('retomada.inatividade_s'))->toBe(86400);

    ($this->as)(fn () => FlowParameter::create(['key' => 'interpretacao.confianca_minima', 'value' => 0.8]));
    expect($snapshot()->get('interpretacao.confianca_minima'))->toBe(0.8);

    ($this->as)(fn () => FlowParameter::create(['key' => 'interpretacao.confianca_minima', 'value' => 0.85, 'flow_definition_id' => FlowDefinition::query()->sole()->id]));
    expect($snapshot()->get('interpretacao.confianca_minima'))->toBe(0.85);
});

it('comandos: valida, importa e publica, publica versão anterior e simula migração', function () {
    $file = base_path('tests/Fixtures/flows/fixture_neutro.yaml');

    $this->artisan('ane:flow:validate', ['file' => $file])->expectsOutputToContain('4 etapas, 17 templates')->assertSuccessful();
    $this->artisan('ane:flow:import', ['tenant' => $this->tenant->slug, 'file' => $file, '--publish' => true])
        ->expectsOutputToContain('fixture_neutro@1 (published)')->assertSuccessful();
    $this->artisan('ane:flow:publish', ['tenant' => $this->tenant->slug, 'flow' => 'fixture_neutro', 'number' => 9])->assertFailed();
    $this->artisan('ane:flow:migrate', ['tenant' => $this->tenant->slug, 'flow' => 'fixture_neutro', 'from' => 1, 'to' => 1, '--dry-run' => true])
        ->expectsOutputToContain('Mapeamento válido')->assertSuccessful();

    $bad = tempnam(sys_get_temp_dir(), 'flow');
    file_put_contents($bad, "schema_version: 1\nfluxo: ruim\netapa_inicial: a\netapas: [{ id: b }]");
    $this->artisan('ane:flow:validate', ['file' => $bad])->expectsOutputToContain('etapa_inicial `a` não existe')->assertFailed();
});
